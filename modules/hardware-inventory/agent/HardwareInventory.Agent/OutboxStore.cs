using Microsoft.Extensions.Configuration;
using Microsoft.Data.Sqlite;
using System.Security.Cryptography;
using System.Text;

namespace HardwareInventory.Agent;

public sealed class OutboxStore(IConfiguration configuration)
{
    private static readonly byte[] Entropy = Encoding.UTF8.GetBytes("Ticket-Hardware-Inventory:outbox-v1");

    private string PathName
    {
        get
        {
            var options = configuration.GetSection("Inventory").Get<AgentOptions>() ?? new();
            Directory.CreateDirectory(options.DataDirectory);
            return Path.Combine(options.DataDirectory, "inventory-outbox.sqlite");
        }
    }

    private SqliteConnection Open()
    {
        var connection = new SqliteConnection(new SqliteConnectionStringBuilder
        {
            DataSource = PathName,
            Mode = SqliteOpenMode.ReadWriteCreate
        }.ToString());
        connection.Open();
        using var command = connection.CreateCommand();
        command.CommandText = """
            PRAGMA journal_mode=WAL;
            PRAGMA synchronous=FULL;
            CREATE TABLE IF NOT EXISTS outbox(
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                payload TEXT NOT NULL,
                captured_at TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                attempts INTEGER NOT NULL DEFAULT 0,
                last_error TEXT NULL
            );
            CREATE INDEX IF NOT EXISTS ix_outbox_id ON outbox(id);
            CREATE TABLE IF NOT EXISTS outbox_dead_letter(
                id INTEGER PRIMARY KEY,
                payload TEXT NOT NULL,
                captured_at TEXT NOT NULL,
                created_at TEXT NOT NULL,
                attempts INTEGER NOT NULL,
                last_error TEXT NULL,
                quarantined_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                quarantine_reason TEXT NOT NULL
            );
            """;
        command.ExecuteNonQuery();
        return connection;
    }

    private int MaximumQueuedSnapshots =>
        Math.Clamp((configuration.GetSection("Inventory").Get<AgentOptions>() ?? new()).MaxQueuedSnapshots, 100, 100000);

    public bool IsAtCapacity()
    {
        using var connection = Open();
        using var command = connection.CreateCommand();
        command.CommandText = "SELECT COUNT(*) FROM outbox";
        return Convert.ToInt64(command.ExecuteScalar()) >= MaximumQueuedSnapshots;
    }

    public int DeadLetterCount
    {
        get
        {
            using var connection = Open();
            using var command = connection.CreateCommand();
            command.CommandText = "SELECT COUNT(*) FROM outbox_dead_letter";
            return Convert.ToInt32(command.ExecuteScalar());
        }
    }

    public void Enqueue(string payload, string captured)
    {
        var encrypted = Convert.ToBase64String(ProtectedData.Protect(
            Encoding.UTF8.GetBytes(payload), Entropy, DataProtectionScope.LocalMachine));

        using var connection = Open();
        using var transaction = connection.BeginTransaction();
        using (var count = connection.CreateCommand())
        {
            count.Transaction = transaction;
            count.CommandText = "SELECT COUNT(*) FROM outbox";
            var queued = Convert.ToInt64(count.ExecuteScalar());
            if (queued >= MaximumQueuedSnapshots)
                throw new InvalidOperationException($"Offline inventory queue reached its safety limit ({MaximumQueuedSnapshots} snapshots); no queued data was deleted.");
        }

        using (var insert = connection.CreateCommand())
        {
            insert.Transaction = transaction;
            insert.CommandText = "INSERT INTO outbox(payload,captured_at) VALUES($payload,$captured)";
            insert.Parameters.AddWithValue("$payload", encrypted);
            insert.Parameters.AddWithValue("$captured", captured);
            insert.ExecuteNonQuery();
        }
        transaction.Commit();
    }

    public (long Id, string Payload)? Peek()
    {
        // A corrupt/unreadable oldest record must not permanently block later
        // snapshots. Preserve its encrypted bytes in the dead-letter table.
        while (true)
        {
            long id;
            string encrypted;
            using (var connection = Open())
            using (var command = connection.CreateCommand())
            {
                command.CommandText = "SELECT id,payload FROM outbox ORDER BY id LIMIT 1";
                using var reader = command.ExecuteReader();
                if (!reader.Read()) return null;
                id = reader.GetInt64(0);
                encrypted = reader.GetString(1);
            }

            try
            {
                var cipher = Convert.FromBase64String(encrypted);
                var clear = ProtectedData.Unprotect(cipher, Entropy, DataProtectionScope.LocalMachine);
                return (id, Encoding.UTF8.GetString(clear));
            }
            catch (Exception ex) when (ex is FormatException or CryptographicException or ArgumentException)
            {
                Quarantine(id, "Local payload could not be decrypted: " + ex.GetType().Name);
            }
        }
    }

    public void Ack(long id)
    {
        using var connection = Open();
        using var command = connection.CreateCommand();
        command.CommandText = "DELETE FROM outbox WHERE id=$id";
        command.Parameters.AddWithValue("$id", id);
        command.ExecuteNonQuery();
    }

    public void Fail(long id, string error)
    {
        using var connection = Open();
        using var command = connection.CreateCommand();
        command.CommandText = "UPDATE outbox SET attempts=attempts+1,last_error=$error WHERE id=$id";
        command.Parameters.AddWithValue("$id", id);
        command.Parameters.AddWithValue("$error", Limit(error, 500));
        command.ExecuteNonQuery();
    }

    public void Quarantine(long id, string reason)
    {
        using var connection = Open();
        using var transaction = connection.BeginTransaction();
        using (var copy = connection.CreateCommand())
        {
            copy.Transaction = transaction;
            copy.CommandText = """
                INSERT OR IGNORE INTO outbox_dead_letter
                    (id,payload,captured_at,created_at,attempts,last_error,quarantine_reason)
                SELECT id,payload,captured_at,created_at,attempts,last_error,$reason
                FROM outbox WHERE id=$id
                """;
            copy.Parameters.AddWithValue("$id", id);
            copy.Parameters.AddWithValue("$reason", Limit(reason, 1000));
            copy.ExecuteNonQuery();
        }
        using (var delete = connection.CreateCommand())
        {
            delete.Transaction = transaction;
            delete.CommandText = "DELETE FROM outbox WHERE id=$id";
            delete.Parameters.AddWithValue("$id", id);
            delete.ExecuteNonQuery();
        }
        transaction.Commit();
    }

    private static string Limit(string? value, int maximum)
    {
        value ??= "";
        return value.Length > maximum ? value[..maximum] : value;
    }
}
