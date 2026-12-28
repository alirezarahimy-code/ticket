using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Microsoft.Extensions.Configuration;
using HardwareInventory.Agent;

SQLitePCL.Batteries_V2.Init();
await RedirectSmoke.RunAsync(new HttpClientHandler { AllowAutoRedirect = false });

if (args.Length == 3 && args[0] == "--seed-outbox")
{
    var seedSettings = new Dictionary<string, string?>
    {
        ["Inventory:AgentId"] = args[2],
        ["Inventory:DataDirectory"] = Path.GetFullPath(args[1]),
        ["Inventory:CredentialFile"] = "agent.token.dpapi",
        ["Inventory:MaxQueuedSnapshots"] = "100"
    };
    var seedConfiguration = new ConfigurationBuilder().AddInMemoryCollection(seedSettings).Build();
    var seedStore = new OutboxStore(seedConfiguration);
    seedStore.Enqueue("{\"schema_version\":1,\"rollback_probe\":\"hwi-rollback-queue-preservation\"}", DateTimeOffset.UtcNow.ToString("O"));
    Console.WriteLine("Seeded one DPAPI-protected SQLite rollback probe.");
    return;
}
var root = Path.Combine(Path.GetTempPath(), "hwi-agent-smoke-" + Guid.NewGuid().ToString("N"));
Directory.CreateDirectory(root);
try
{
    var agentId = Guid.NewGuid().ToString();
    var settings = new Dictionary<string, string?>
    {
        ["Inventory:AgentId"] = agentId,
        ["Inventory:DataDirectory"] = root,
        ["Inventory:CredentialFile"] = "agent.token.dpapi",
        ["Inventory:Endpoint"] = "https://ticket.example/api/hardware-inventory.php",
        ["Inventory:MaxQueuedSnapshots"] = "100"
    };
    var configuration = new ConfigurationBuilder().AddInMemoryCollection(settings).Build();

    // Validate the same LocalMachine DPAPI entropy contract used by install.ps1.
    const string expectedToken = "smoke-test-agent-token-0123456789";
    var entropy = Encoding.UTF8.GetBytes("Ticket-Hardware-Inventory:" + agentId);
    var protectedToken = ProtectedData.Protect(Encoding.UTF8.GetBytes(expectedToken), entropy, DataProtectionScope.LocalMachine);
    File.WriteAllBytes(Path.Combine(root, "agent.token.dpapi"), protectedToken);
    var actualToken = new CredentialStore(configuration).ReadToken();
    if (actualToken != expectedToken) throw new Exception("DPAPI credential round-trip failed.");

    // Verify encrypted SQLite queue enqueue -> peek -> failure retention -> ack.
    var store = new OutboxStore(configuration);
    const string payload = "{\"schema_version\":1,\"computer\":{\"hostname\":\"HWI-SMOKE\"}}";
    var captured = DateTimeOffset.UtcNow.ToString("O");
    store.Enqueue(payload, captured);
    var first = store.Peek() ?? throw new Exception("Outbox did not return its queued item.");
    if (first.Payload != payload) throw new Exception("Outbox payload round-trip failed.");
    store.Fail(first.Id, "simulated offline");
    var retained = store.Peek() ?? throw new Exception("Outbox discarded an item after a failed send.");
    if (retained.Id != first.Id || retained.Payload != payload) throw new Exception("Outbox retry did not retain the original item.");
    store.Ack(retained.Id);
    if (store.Peek() is not null) throw new Exception("Outbox acknowledgement did not remove the item.");

    // Permanent payload rejection is quarantined with encrypted evidence and
    // must not block a newer valid snapshot.
    store.Enqueue("""{"schema_version":1,"poison":true}""", captured);
    var poison = store.Peek() ?? throw new Exception("Poison snapshot was not queued.");
    store.Quarantine(poison.Id, "smoke-test permanent rejection");
    if (store.DeadLetterCount != 1) throw new Exception("Dead-letter evidence was not retained.");
    store.Enqueue(payload, captured);
    var afterPoison = store.Peek() ?? throw new Exception("A valid snapshot behind a quarantined item was blocked.");
    if (afterPoison.Payload != payload) throw new Exception("Outbox did not continue after quarantine.");
    store.Ack(afterPoison.Id);

    // The queue must fail closed at its configured limit rather than silently
    // deleting unacknowledged inventory when connectivity is unavailable.
    for (var i = 0; i < 100; i++) store.Enqueue(payload, captured);
    var queueLimitRejected = false;
    try { store.Enqueue(payload, captured); }
    catch (InvalidOperationException) { queueLimitRejected = true; }
    if (!queueLimitRejected || !store.IsAtCapacity()) throw new Exception("Outbox did not enforce its configured safety limit.");
    if (store.Peek() is null) throw new Exception("Outbox queue limit removed pending data.");
    using (var cleanup = new Microsoft.Data.Sqlite.SqliteConnection(new Microsoft.Data.Sqlite.SqliteConnectionStringBuilder { DataSource = Path.Combine(root, "inventory-outbox.sqlite") }.ToString()))
    {
        cleanup.Open();
        using var clear = cleanup.CreateCommand();
        clear.CommandText = "DELETE FROM outbox";
        clear.ExecuteNonQuery();
    }

    // A successful HTTP status without the explicit API ACK must never dequeue data.
    var credentials = new CredentialStore(configuration);
    using (var badHttp = new HttpClient(new StubHandler("{\"ok\":true}")))
    {
        var transport = new InventoryTransport(badHttp, configuration, credentials);
        var rejected = false;
        try { await transport.SendAsync(payload, CancellationToken.None); }
        catch (HttpRequestException) { rejected = true; }
        if (!rejected) throw new Exception("Transport accepted a success response without acknowledged=true.");
    }
    using (var rejectedHttp = new HttpClient(new StatusHandler(System.Net.HttpStatusCode.UnprocessableEntity, """{"ok":false}""")))
    {
        var transport = new InventoryTransport(rejectedHttp, configuration, credentials);
        var rejected = false;
        try { await transport.SendAsync(payload, CancellationToken.None); }
        catch (HttpRequestException ex) { rejected = ex.StatusCode == System.Net.HttpStatusCode.UnprocessableEntity; }
        if (!rejected) throw new Exception("Transport did not preserve permanent HTTP status for outbox quarantine.");
    }

    using (var goodHttp = new HttpClient(new StubHandler("{\"ok\":true,\"acknowledged\":true}")))
    {
        var transport = new InventoryTransport(goodHttp, configuration, credentials);
        await transport.SendAsync(payload, CancellationToken.None);
    }

    // Exercise the real WMI/registry/AD collector on a Windows runner. The runner
    // need not be domain joined; the directory collector must report that state safely.
    var collector = new InventoryCollector(new DirectoryCollector());
    var (inventoryJson, capturedAt) = await collector.CollectAsync(CancellationToken.None);
    using var inventory = JsonDocument.Parse(inventoryJson);
    var document = inventory.RootElement;
    foreach (var required in new[] { "schema_version", "captured_at", "computer", "bios", "operating_system", "processors", "memory_modules", "physical_disks", "network_adapters", "installed_software", "directory" })
    {
        if (!document.TryGetProperty(required, out _))
            throw new Exception($"Inventory snapshot is missing required section '{required}'.");
    }
    if (!DateTimeOffset.TryParse(capturedAt, out _))
        throw new Exception("Collector returned an invalid capture timestamp.");

    Console.WriteLine("Agent smoke: DPAPI, SQLite retry/ack/queue cap, explicit API ACK validation, and Windows inventory collector schema passed.");
}
finally
{
    try { Directory.Delete(root, true); } catch { }
}


sealed class StubHandler(string responseBody) : HttpMessageHandler
{
    protected override Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken cancellationToken)
    {
        if (request.Headers.Authorization is not null) throw new Exception("Unexpected Authorization header.");
        if (!request.Headers.Contains("X-Agent-Token") || !request.Headers.Contains("X-Agent-Nonce"))
            throw new Exception("Agent authentication headers are missing.");
        return Task.FromResult(new HttpResponseMessage(System.Net.HttpStatusCode.OK)
        {
            Content = new StringContent(responseBody, Encoding.UTF8, "application/json")
        });
    }
}

sealed class StatusHandler(System.Net.HttpStatusCode status, string responseBody) : HttpMessageHandler
{
    protected override Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken cancellationToken) =>
        Task.FromResult(new HttpResponseMessage(status)
        {
            Content = new StringContent(responseBody, Encoding.UTF8, "application/json")
        });
}
