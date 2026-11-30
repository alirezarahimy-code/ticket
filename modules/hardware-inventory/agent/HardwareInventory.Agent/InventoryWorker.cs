namespace HardwareInventory.Agent;
public sealed class InventoryWorker(ILogger<InventoryWorker> log,IConfiguration configuration,InventoryCollector collector,OutboxStore outbox,InventoryTransport transport):BackgroundService {
 protected override async Task ExecuteAsync(CancellationToken ct) {
  var o=configuration.GetSection("Inventory").Get<AgentOptions>()??new();
  var interval=TimeSpan.FromMinutes(Math.Clamp(o.IntervalMinutes,15,10080));
  var nextCollection=DateTimeOffset.MinValue;
  while(!ct.IsCancellationRequested) {
   try {
    if(DateTimeOffset.UtcNow>=nextCollection) {
     var (json,captured)=await collector.CollectAsync(ct);
     outbox.Enqueue(json,captured);
     nextCollection=DateTimeOffset.UtcNow+interval;
    }
    await Drain(ct);
   } catch(OperationCanceledException) when(ct.IsCancellationRequested){break;}
   catch(Exception ex){log.LogError(ex,"Inventory collection/sync failed; local outbox retained.");}
   // Retry the offline queue every five minutes even when collection is daily.
   await Task.Delay(TimeSpan.FromMinutes(5),ct);
  }
 }
 private async Task Drain(CancellationToken ct) {
  for(var i=0;i<25&&!ct.IsCancellationRequested;i++){var item=outbox.Peek();if(item is null)return;
   try{await transport.SendAsync(item.Value.Payload,ct);outbox.Ack(item.Value.Id);log.LogInformation("Snapshot {Id} acknowledged.",item.Value.Id);}
   catch(OperationCanceledException) when(ct.IsCancellationRequested){throw;}
   catch(Exception ex){outbox.Fail(item.Value.Id,ex.Message);log.LogWarning(ex,"Snapshot {Id} retained in offline queue.",item.Value.Id);return;}
  }
 }
}
