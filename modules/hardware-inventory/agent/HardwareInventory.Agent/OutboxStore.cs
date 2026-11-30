using Microsoft.Data.Sqlite;
namespace HardwareInventory.Agent;
public sealed class OutboxStore(IConfiguration configuration) {
 private string PathName {get{var o=configuration.GetSection("Inventory").Get<AgentOptions>()??new();Directory.CreateDirectory(o.DataDirectory);return Path.Combine(o.DataDirectory,"inventory-outbox.sqlite");}}
 private SqliteConnection Open(){var c=new SqliteConnection(new SqliteConnectionStringBuilder{DataSource=PathName,Mode=SqliteOpenMode.ReadWriteCreate}.ToString());c.Open();using var q=c.CreateCommand();q.CommandText="""
 PRAGMA journal_mode=WAL; PRAGMA synchronous=FULL;
 CREATE TABLE IF NOT EXISTS outbox(id INTEGER PRIMARY KEY AUTOINCREMENT,payload TEXT NOT NULL,captured_at TEXT NOT NULL,created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,attempts INTEGER NOT NULL DEFAULT 0,last_error TEXT NULL);
 CREATE INDEX IF NOT EXISTS ix_outbox_id ON outbox(id);
 """;q.ExecuteNonQuery();return c;}
 public void Enqueue(string payload,string captured){using var c=Open();using var q=c.CreateCommand();q.CommandText="INSERT INTO outbox(payload,captured_at) VALUES($p,$t)";q.Parameters.AddWithValue("$p",payload);q.Parameters.AddWithValue("$t",captured);q.ExecuteNonQuery();}
 public (long Id,string Payload)? Peek(){using var c=Open();using var q=c.CreateCommand();q.CommandText="SELECT id,payload FROM outbox ORDER BY id LIMIT 1";using var r=q.ExecuteReader();return r.Read()?(r.GetInt64(0),r.GetString(1)):null;}
 public void Ack(long id){using var c=Open();using var q=c.CreateCommand();q.CommandText="DELETE FROM outbox WHERE id=$id";q.Parameters.AddWithValue("$id",id);q.ExecuteNonQuery();}
 public void Fail(long id,string error){using var c=Open();using var q=c.CreateCommand();q.CommandText="UPDATE outbox SET attempts=attempts+1,last_error=$e WHERE id=$id";q.Parameters.AddWithValue("$id",id);q.Parameters.AddWithValue("$e",error.Length>500?error[..500]:error);q.ExecuteNonQuery();}
}
