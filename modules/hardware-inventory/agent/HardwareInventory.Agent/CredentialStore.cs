using Microsoft.Extensions.Configuration;
using System.Security.Cryptography;
using System.Text;
namespace HardwareInventory.Agent;
public sealed class CredentialStore(IConfiguration configuration) {
 public string ReadToken() {
  var o=configuration.GetSection("Inventory").Get<AgentOptions>()??new();
  var path=Path.Combine(o.DataDirectory,o.CredentialFile);
  if(!File.Exists(path)) throw new InvalidOperationException("DPAPI credential file is missing.");
  var bytes=ProtectedData.Unprotect(File.ReadAllBytes(path),Encoding.UTF8.GetBytes("Ticket-Hardware-Inventory:"+o.AgentId),DataProtectionScope.LocalMachine);
  return Encoding.UTF8.GetString(bytes);
 }
}
