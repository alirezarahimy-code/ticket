namespace HardwareInventory.Agent;
public sealed class InventoryWorker(ILogger<InventoryWorker> log,IConfiguration configuration,InventoryCollector collector,OutboxStore outbox,InventoryTransport transport):BackgroundService {
 protected override async Task ExecuteAsync(CancellationToken ct) {
  var o=configuration.GetSection("Inventory").Get<AgentOptions>()??new();
  var interval=TimeSpan.FromMinutes(Math.Clamp(o.IntervalMinutes,15,10080));
  var nextCollection=DateTimeOffset.MinValue;
  while(!ct.IsCancellationRequested) {
   try {
    // Drain first. If the queue is full, do not collect and lose a new
    // snapshot; free capacity before the next collection attempt.
    await Drain(ct);
    if(DateTimeOffset.UtcNow>=nextCollection) {
     if(outbox.IsAtCapacity()) {
      log.LogWarning("Inventory outbox is at its configured limit; collection is deferred until queued snapshots are acknowledged.");
     } else {
      var (json,captured)=await collector.CollectAsync(ct);
      outbox.Enqueue(json,captured);
      nextCollection=DateTimeOffset.UtcNow+interval;
      // Do not wait for the next one-minute poll after a fresh collection.
      await Drain(ct);
     }
    }
   } catch(OperationCanceledException) when(ct.IsCancellationRequested){break;}
   catch(Exception ex){log.LogError(ex,"Inventory collection/sync failed; local outbox retained.");}
   // Frequent bounded draining allows a large offline backlog to recover without unbounded loops.
   await Task.Delay(TimeSpan.FromMinutes(1),ct);
  }
 }
 private async Task Drain(CancellationToken ct) {
  for(var i=0;i<250&&!ct.IsCancellationRequested;i++){var item=outbox.Peek();if(item is null)return;
   try{await transport.SendAsync(item.Value.Payload,ct);outbox.Ack(item.Value.Id);log.LogInformation("Snapshot {Id} acknowledged.",item.Value.Id);}
   catch(OperationCanceledException) when(ct.IsCancellationRequested){throw;}
   catch(Exception ex){outbox.Fail(item.Value.Id,ex.Message);log.LogWarning(ex,"Snapshot {Id} retained in offline queue.",item.Value.Id);return;}
  }
 }
}
