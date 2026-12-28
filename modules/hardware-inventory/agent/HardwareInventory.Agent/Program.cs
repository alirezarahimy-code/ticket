using HardwareInventory.Agent;
using System.Diagnostics;

SQLitePCL.Batteries_V2.Init();

// Verification mode: collect and print the exact document the service would send,
// without touching the outbox, the stored token or the API. Used by the build kit
// and by administrators who want to compare the Agent with the local collector.
if (args.Any(argument => string.Equals(argument, "--print-payload", StringComparison.OrdinalIgnoreCase)))
{
    var probe = new InventoryCollector(new DirectoryCollector());
    var (document, capturedAt) = await probe.CollectAsync(CancellationToken.None);
    Console.WriteLine(document);
    Console.Error.WriteLine($"captured_at={capturedAt}");
    return 0;
}

// Inventory collection is a background maintenance task. Keep its process
// below normal foreground priority so interactive user work wins CPU scheduling.
try
{
    using var process = Process.GetCurrentProcess();
    process.PriorityClass = ProcessPriorityClass.BelowNormal;
}
catch (Exception ex) when (ex is InvalidOperationException or System.ComponentModel.Win32Exception or PlatformNotSupportedException)
{
    // Priority is a best-effort safeguard; collection must remain functional
    // on Windows editions/policies that do not permit changing process priority.
}

var builder = Host.CreateApplicationBuilder(new HostApplicationBuilderSettings
{
    Args = args,
    ContentRootPath = AppContext.BaseDirectory
});
builder.Services.AddWindowsService(options => options.ServiceName = "TicketHardwareInventory");
builder.Services.AddSingleton<CredentialStore>();
builder.Services.AddSingleton<OutboxStore>();
builder.Services.AddSingleton<DirectoryCollector>();
builder.Services.AddSingleton<InventoryCollector>();
builder.Services.AddHttpClient<InventoryTransport>(client => client.Timeout = TimeSpan.FromSeconds(30))
    // Inventory credentials must never be forwarded to a redirect destination.
    .ConfigurePrimaryHttpMessageHandler(() => new HttpClientHandler { AllowAutoRedirect = false });
builder.Services.AddHostedService<InventoryWorker>();
await builder.Build().RunAsync();
return 0;
