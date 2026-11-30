using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.Hosting;
using Microsoft.Extensions.Logging;

namespace Ticket.HardwareInventory.Agent;

internal static class InventoryServiceHost
{
    public static async Task<int> RunAsync(string[] args)
    {
        Environment.SetEnvironmentVariable("TICKET_INVENTORY_PREFER_PROTECTED_TOKEN", "true");
        Environment.SetEnvironmentVariable("TICKET_INVENTORY_DATA_DIR", Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData),
            "Ticket", "HardwareInventory", "service-data"));
        using var host = Host.CreateDefaultBuilder(Array.Empty<string>())
            .UseWindowsService(options => options.ServiceName = "Ticket Hardware Inventory")
            .ConfigureLogging(logging =>
            {
                logging.ClearProviders();
                logging.AddEventLog(settings => settings.SourceName = "Ticket Hardware Inventory");
            })
            .ConfigureServices(services =>
            {
                services.Configure<HostOptions>(options => options.ShutdownTimeout = TimeSpan.FromMinutes(2));
                services.AddHostedService<InventoryAgentWorker>();
            })
            .Build();

        await host.RunAsync();
        return 0;
    }
}
