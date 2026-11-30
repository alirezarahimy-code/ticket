using Microsoft.Extensions.Configuration;
using Microsoft.Data.Sqlite;
using System.Security.Cryptography;
using System.Text;
namespace HardwareInventory.Agent;
public sealed class OutboxStore(IConfiguration configuration) {
 private static readonly byte[] Entropy=Encoding.UTF8.GetBytes("Ticket-Hardware-Inventory:outbox-v1");
 private string PathName {get{var o=configuration.GetSection("Inventory").Get<AgentOptions>()??new();Directory.CreateDirectory(o.DataDirectory);return Path.Combine(o.DataDirectory,"inventory-outbox.sqlite");}}
 private SqliteConnection Open(){var c=new SqliteConnection(new SqliteConnectionStringBuilder{DataSource=PathName,Mode=SqliteOpenMode.ReadWriteCreate}.ToString());c.Open();using var q=c.CreateCommand();q.CommandText="""
 PRAGMA journal_mode=WAL; PRAGMA synchronous=FULL;
 CREATE TABLE IF NOT EXISTS outbox(id INTEGER PRIMARY KEY AUTOINCREMENT,payload TEXT NOT NULL,captured_at TEXT NOT NULL,created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,attempts INTEGER NOT NULL DEFAULT 0,last_error TEXT NULL);
 CREATE INDEX IF NOT EXISTS ix_outbox_id ON outbox(id);
 """;q.ExecuteNonQuery();return c;}
 private int MaximumQueuedSnapshots => Math.Clamp((configuration.GetSection("Inventory").Get<AgentOptions>()??new()).MaxQueuedSnapshots,100,100000);
 public bool IsAtCapacity(){
  using var c=Open();using var q=c.CreateCommand();q.CommandText="SELECT COUNT(*) FROM outbox";
  return Convert.ToInt64(q.ExecuteScalar())>=MaximumQueuedSnapshots;
 }
 public void Enqueue(string payload,string captured){
  var encrypted=Convert.ToBase64String(ProtectedData.Protect(Encoding.UTF8.GetBytes(payload),Entropy,DataProtectionScope.LocalMachine));
  using var c=Open();
  using(var count=c.CreateCommand()){
   count.CommandText="SELECT COUNT(*) FROM outbox";
   var queued=Convert.ToInt64(count.ExecuteScalar());
   if(queued>=MaximumQueuedSnapshots)throw new InvalidOperationException($"Offline inventory queue reached its safety limit ({MaximumQueuedSnapshots} snapshots); no queued data was deleted.");
  }
  using var q=c.CreateCommand();q.CommandText="INSERT INTO outbox(payload,captured_at) VALUES($p,$t)";q.Parameters.AddWithValue("$p",encrypted);q.Parameters.AddWithValue("$t",captured);q.ExecuteNonQuery();
 }
 public (long Id,string Payload)? Peek(){
  using var c=Open();using var q=c.CreateCommand();q.CommandText="SELECT id,payload FROM outbox ORDER BY id LIMIT 1";using var r=q.ExecuteReader();
  if(!r.Read())return null;
  var encrypted=Convert.FromBase64String(r.GetString(1));
  var clear=ProtectedData.Unprotect(encrypted,Entropy,DataProtectionScope.LocalMachine);
  return (r.GetInt64(0),Encoding.UTF8.GetString(clear));
 }
 public void Ack(long id){using var c=Open();using var q=c.CreateCommand();q.CommandText="DELETE FROM outbox WHERE id=$id";q.Parameters.AddWithValue("$id",id);q.ExecuteNonQuery();}
 public void Fail(long id,string error){using var c=Open();using var q=c.CreateCommand();q.CommandText="UPDATE outbox SET attempts=attempts+1,last_error=$e WHERE id=$id";q.Parameters.AddWithValue("$id",id);q.Parameters.AddWithValue("$e",error.Length>500?error[..500]:error);q.ExecuteNonQuery();}
}
