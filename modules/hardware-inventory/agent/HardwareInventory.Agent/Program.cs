using HardwareInventory.Agent;
var builder=Host.CreateApplicationBuilder(args);
builder.Services.AddWindowsService(o=>o.ServiceName="Ticket Hardware Inventory Agent");
builder.Services.AddSingleton<CredentialStore>();
builder.Services.AddSingleton<OutboxStore>();
builder.Services.AddSingleton<InventoryCollector>();
builder.Services.AddHttpClient<InventoryTransport>(c=>c.Timeout=TimeSpan.FromSeconds(30));
builder.Services.AddHostedService<InventoryWorker>();
await builder.Build().RunAsync();
