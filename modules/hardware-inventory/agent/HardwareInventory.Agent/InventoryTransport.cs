using Microsoft.Extensions.Configuration;
using System.Text;
using System.Text.Json;
namespace HardwareInventory.Agent;
public sealed class InventoryTransport(HttpClient http,IConfiguration configuration,CredentialStore credentials) {
 public async Task SendAsync(string payload,CancellationToken ct) {
  var o=configuration.GetSection("Inventory").Get<AgentOptions>()??new();
  if(!Uri.TryCreate(o.Endpoint,UriKind.Absolute,out var uri)||uri.Scheme!=Uri.UriSchemeHttps)throw new InvalidOperationException("Inventory.Endpoint must use HTTPS.");
  using var request=new HttpRequestMessage(HttpMethod.Post,uri){Content=new StringContent(payload,Encoding.UTF8,"application/json")};
  request.Headers.Add("X-Agent-Id",o.AgentId);request.Headers.Add("X-Agent-Token",credentials.ReadToken());
  request.Headers.Add("X-Agent-Timestamp",DateTimeOffset.UtcNow.ToUnixTimeSeconds().ToString());request.Headers.Add("X-Agent-Nonce",Guid.NewGuid().ToString());
  using var response=await http.SendAsync(request,HttpCompletionOption.ResponseHeadersRead,ct);
  if(!response.IsSuccessStatusCode){var detail=await response.Content.ReadAsStringAsync(ct);throw new HttpRequestException($"API {(int)response.StatusCode}: {detail}");}
  await using var responseStream=await response.Content.ReadAsStreamAsync(ct);
  using var acknowledgement=await JsonDocument.ParseAsync(responseStream,cancellationToken:ct);
  var root=acknowledgement.RootElement;
  if(!root.TryGetProperty("ok",out var ok)||ok.ValueKind!=JsonValueKind.True
     ||!root.TryGetProperty("acknowledged",out var accepted)||accepted.ValueKind!=JsonValueKind.True)
   throw new HttpRequestException("Inventory API response did not contain a valid acknowledgement; the snapshot remains queued.");
 }
}
