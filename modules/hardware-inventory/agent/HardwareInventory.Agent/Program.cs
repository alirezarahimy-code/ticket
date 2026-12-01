using HardwareInventory.Agent;
using System.Diagnostics;

SQLitePCL.Batteries_V2.Init();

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
builder.Services.AddHttpClient<InventoryTransport>(client => client.Timeout = TimeSpan.FromSeconds(30));
builder.Services.AddHostedService<InventoryWorker>();
await builder.Build().RunAsync();
