using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Microsoft.Extensions.Configuration;
using HardwareInventory.Agent;

SQLitePCL.Batteries_V2.Init();
var root = Path.Combine(Path.GetTempPath(), "hwi-agent-smoke-" + Guid.NewGuid().ToString("N"));
Directory.CreateDirectory(root);
try
{
    var agentId = Guid.NewGuid().ToString();
    var settings = new Dictionary<string, string?>
    {
        ["Inventory:AgentId"] = agentId,
        ["Inventory:DataDirectory"] = root,
        ["Inventory:CredentialFile"] = "agent.token.dpapi"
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

    Console.WriteLine("Agent smoke: DPAPI credential round-trip, SQLite offline queue retry/ack, and Windows inventory collector schema passed.");
}
finally
{
    try { Directory.Delete(root, true); } catch { }
}
