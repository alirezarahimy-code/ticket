using Microsoft.Extensions.Hosting;
using Microsoft.Extensions.Logging;

namespace Ticket.HardwareInventory.Agent;

internal sealed class InventoryAgentWorker(ILogger<InventoryAgentWorker> logger) : BackgroundService
{
    protected override async Task ExecuteAsync(CancellationToken stoppingToken)
    {
        var configured = Environment.GetEnvironmentVariable("TICKET_INVENTORY_INTERVAL_MINUTES");
        var minutes = int.TryParse(configured, out var parsed) && parsed is >= 15 and <= 1440 ? parsed : 360;
        var interval = TimeSpan.FromMinutes(minutes);

        logger.LogInformation("Hardware Inventory service started. Scan interval: {IntervalMinutes} minutes.", minutes);

        while (!stoppingToken.IsCancellationRequested)
        {
            try
            {
                var inventoryResult = await Program.RunInventoryAsync();
                if (inventoryResult == 0)
                    logger.LogInformation("Hardware inventory cycle completed.");
                else
                    logger.LogWarning("Hardware inventory cycle returned exit code {ExitCode}. Review the local outbox and service configuration.", inventoryResult);

                var adServer = Environment.GetEnvironmentVariable("TICKET_AD_SERVER");
                var directoryUrl = Environment.GetEnvironmentVariable("TICKET_INVENTORY_DIRECTORY_URL");
                if (!string.IsNullOrWhiteSpace(adServer) && !string.IsNullOrWhiteSpace(directoryUrl))
                {
                    var directoryResult = await DirectorySyncClient.RunAsync();
                    if (directoryResult == 0)
                        logger.LogInformation("Active Directory synchronization cycle completed.");
                    else
                        logger.LogWarning("Active Directory synchronization returned exit code {ExitCode}; inspect the directory outbox and service configuration.", directoryResult);
                }
            }
            catch (Exception ex)
            {
                logger.LogError(ex, "Unhandled error during Hardware Inventory service cycle.");
            }

            try
            {
                await Task.Delay(interval, stoppingToken);
            }
            catch (OperationCanceledException) when (stoppingToken.IsCancellationRequested)
            {
                break;
            }
        }

        logger.LogInformation("Hardware Inventory service is stopping.");
    }
}
