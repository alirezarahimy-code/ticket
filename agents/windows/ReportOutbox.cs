using System.Net;
using System.Text;

namespace Ticket.HardwareInventory.Agent;

internal static class ReportOutbox
{
    private const int MaxPendingReports = 1000;
    private const long MaxPendingBytes = 1024L * 1024 * 1024;

    private static string DirectoryPath
    {
        get
        {
            var configuredRoot = Environment.GetEnvironmentVariable("TICKET_INVENTORY_DATA_DIR")?.Trim();
            var root = !string.IsNullOrWhiteSpace(configuredRoot)
                ? configuredRoot
                : Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "Ticket", "HardwareInventory");
            return Path.Combine(root, "outbox");
        }
    }

    public static string Enqueue(string json, Guid reportId)
    {
        Directory.CreateDirectory(DirectoryPath);
        var bytes = Encoding.UTF8.GetBytes(json);
        var files = new DirectoryInfo(DirectoryPath).GetFiles("*.json");
        var pendingBytes = files.Sum(file => file.Length);
        if (files.Length >= MaxPendingReports || pendingBytes + bytes.Length > MaxPendingBytes)
            throw new IOException("Local inventory outbox is full; no queued report was deleted.");

        var finalPath = Path.Combine(DirectoryPath, $"{DateTimeOffset.UtcNow:yyyyMMddHHmmssfffffff}-{reportId:D}.json");
        var temporaryPath = finalPath + ".tmp";
        File.WriteAllBytes(temporaryPath, bytes);
        File.Move(temporaryPath, finalPath);
        return finalPath;
    }

    public static async Task<(int Sent, int Remaining)> FlushAsync(HttpClient http, Uri endpoint)
    {
        if (!Directory.Exists(DirectoryPath)) return (0, 0);
        var sent = 0;
        var files = new DirectoryInfo(DirectoryPath).GetFiles("*.json").OrderBy(file => file.Name).ToArray();
        foreach (var file in files)
        {
            string json;
            try { json = await File.ReadAllTextAsync(file.FullName, Encoding.UTF8); }
            catch (IOException) { break; }

            var delivered = false;
            for (var attempt = 0; attempt < 5; attempt++)
            {
                try
                {
                    using var body = new StringContent(json, Encoding.UTF8, "application/json");
                    using var response = await http.PostAsync(endpoint, body);
                    var responseText = await response.Content.ReadAsStringAsync();
                    if (response.IsSuccessStatusCode)
                    {
                        File.Delete(file.FullName);
                        sent++;
                        delivered = true;
                        break;
                    }

                    var transient = response.StatusCode == HttpStatusCode.TooManyRequests || (int)response.StatusCode >= 500;
                    if (!transient || attempt == 4)
                    {
                        Console.Error.WriteLine($"Queued report retained ({file.Name}); HTTP {(int)response.StatusCode}: {Limit(responseText, 500)}");
                        break;
                    }

                    var delay = response.Headers.RetryAfter?.Delta ?? TimeSpan.FromSeconds(Math.Pow(2, attempt + 1));
                    if (delay <= TimeSpan.Zero) delay = TimeSpan.FromSeconds(2);
                    await Task.Delay(delay > TimeSpan.FromSeconds(30) ? TimeSpan.FromSeconds(30) : delay);
                }
                catch (Exception ex) when (ex is HttpRequestException or TaskCanceledException or IOException)
                {
                    if (attempt == 4)
                    {
                        Console.Error.WriteLine($"Queued report retained ({file.Name}); upload failed: {ex.Message}");
                        break;
                    }
                    await Task.Delay(TimeSpan.FromSeconds(Math.Pow(2, attempt + 1)));
                }
            }

            if (!delivered) break; // Preserve order; retry remaining reports on the next run.
        }

        var remaining = Directory.Exists(DirectoryPath) ? Directory.GetFiles(DirectoryPath, "*.json").Length : 0;
        return (sent, remaining);
    }

    private static string Limit(string value, int max) => value.Length <= max ? value : value[..max];
}
