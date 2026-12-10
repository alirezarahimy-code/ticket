namespace HardwareInventory.Agent;

public sealed class InventoryWorker(
    ILogger<InventoryWorker> log,
    IConfiguration configuration,
    InventoryCollector collector,
    OutboxStore outbox,
    InventoryTransport transport) : BackgroundService
{
    protected override async Task ExecuteAsync(CancellationToken ct)
    {
        var options = configuration.GetSection("Inventory").Get<AgentOptions>() ?? new();
        var interval = TimeSpan.FromMinutes(Math.Clamp(options.IntervalMinutes, 15, 10080));
        var nextCollection = DateTimeOffset.MinValue;

        if (outbox.DeadLetterCount > 0)
            log.LogWarning("Agent starts with {Count} quarantined snapshot(s). Encrypted evidence is retained in the local outbox database.", outbox.DeadLetterCount);

        while (!ct.IsCancellationRequested)
        {
            try
            {
                await Drain(ct);
                if (DateTimeOffset.UtcNow >= nextCollection)
                {
                    if (outbox.IsAtCapacity())
                    {
                        log.LogWarning("Inventory outbox is full; collection is deferred. No unacknowledged snapshot will be deleted.");
                    }
                    else
                    {
                        var (json, captured) = await collector.CollectAsync(ct);
                        outbox.Enqueue(json, captured);
                        nextCollection = DateTimeOffset.UtcNow + interval;
                    }
                }
            }
            catch (OperationCanceledException) when (ct.IsCancellationRequested)
            {
                break;
            }
            catch (Exception ex)
            {
                log.LogError(ex, "Inventory collection/sync failed; local outbox retained.");
            }

            await Task.Delay(TimeSpan.FromMinutes(1), ct);
        }
    }

    private async Task Drain(CancellationToken ct)
    {
        // Bound each pass so a large backlog cannot monopolize the service.
        for (var i = 0; i < 250 && !ct.IsCancellationRequested; i++)
        {
            var item = outbox.Peek();
            if (item is null) return;

            try
            {
                await transport.SendAsync(item.Value.Payload, ct);
                outbox.Ack(item.Value.Id);
                log.LogInformation("Snapshot {Id} acknowledged.", item.Value.Id);
            }
            catch (OperationCanceledException) when (ct.IsCancellationRequested)
            {
                throw;
            }
            catch (HttpRequestException ex) when (IsPermanentPayloadRejection(ex.StatusCode))
            {
                // A permanently invalid/oversized payload is isolated, not
                // retried forever ahead of newer valid snapshots.
                outbox.Quarantine(item.Value.Id,
                    $"API permanently rejected snapshot with HTTP {(int?)ex.StatusCode}: {ex.Message}");
                log.LogError(ex, "Snapshot {Id} was quarantined after a permanent API rejection. Encrypted payload is retained for diagnosis.", item.Value.Id);
                continue;
            }
            catch (Exception ex)
            {
                // Network, authentication, rate-limit and server failures remain
                // retryable. Authentication errors may clear after token rotation.
                outbox.Fail(item.Value.Id, ex.Message);
                log.LogWarning(ex, "Snapshot {Id} retained in offline queue; retry will occur later.", item.Value.Id);
                return;
            }
        }
    }

    private static bool IsPermanentPayloadRejection(System.Net.HttpStatusCode? status) =>
        status is System.Net.HttpStatusCode.BadRequest
            or System.Net.HttpStatusCode.RequestEntityTooLarge
            or System.Net.HttpStatusCode.UnsupportedMediaType
            or System.Net.HttpStatusCode.UnprocessableEntity;
}
