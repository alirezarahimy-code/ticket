using System.Security.Cryptography;
using System.Text;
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

    Console.WriteLine("Agent smoke: DPAPI credential round-trip and SQLite offline queue retry/ack passed.");
}
finally
{
    try { Directory.Delete(root, true); } catch { }
}
