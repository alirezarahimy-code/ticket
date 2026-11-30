using System.DirectoryServices.Protocols;
using System.Globalization;
using System.Net;
using System.Net.Http.Headers;
using System.Security.Principal;
using System.Text;
using System.Text.Json;
using System.Text.Json.Serialization;

namespace Ticket.HardwareInventory.Agent;

internal static class DirectorySyncClient
{
    private const int PageSize = 500;
    private const int UploadBatchSize = 250;
    private static readonly JsonSerializerOptions JsonOptions = new(JsonSerializerDefaults.Web)
    {
        DefaultIgnoreCondition = JsonIgnoreCondition.WhenWritingNull
    };

    public static async Task<int> RunAsync()
    {
        var server = Environment.GetEnvironmentVariable("TICKET_AD_SERVER")?.Trim();
        var baseDn = Environment.GetEnvironmentVariable("TICKET_AD_BASE_DN")?.Trim();
        var domain = Environment.GetEnvironmentVariable("TICKET_AD_DOMAIN")?.Trim();
        var endpoint = Environment.GetEnvironmentVariable("TICKET_INVENTORY_DIRECTORY_URL")?.Trim();
        var token = Environment.GetEnvironmentVariable("TICKET_INVENTORY_TOKEN")?.Trim();
        var useLdaps = !string.Equals(Environment.GetEnvironmentVariable("TICKET_AD_LDAPS"), "false", StringComparison.OrdinalIgnoreCase);
        var portText = Environment.GetEnvironmentVariable("TICKET_AD_PORT");
        var port = int.TryParse(portText, out var configuredPort) ? configuredPort : useLdaps ? 636 : 389;

        if (string.IsNullOrWhiteSpace(server) || string.IsNullOrWhiteSpace(baseDn) ||
            string.IsNullOrWhiteSpace(domain) || string.IsNullOrWhiteSpace(endpoint) ||
            string.IsNullOrWhiteSpace(token))
        {
            Console.Error.WriteLine("Set TICKET_AD_SERVER, TICKET_AD_BASE_DN, TICKET_AD_DOMAIN, TICKET_INVENTORY_DIRECTORY_URL and TICKET_INVENTORY_TOKEN.");
            return 2;
        }
        if (!Uri.TryCreate(endpoint, UriKind.Absolute, out var uri) || uri.Scheme != Uri.UriSchemeHttps)
        {
            Console.Error.WriteLine("Directory sync endpoint must use HTTPS.");
            return 2;
        }
        if (token.Length != 64 || !token.All(Uri.IsHexDigit))
        {
            Console.Error.WriteLine("Agent token must be 64 hexadecimal characters.");
            return 2;
        }

        var started = DateTimeOffset.UtcNow;
        var syncId = Guid.NewGuid();
        var total = 0;
        var uploaded = 0;
        var queued = 0;
        var invalidRecords = 0;
        var pending = new List<DirectoryComputer>(UploadBatchSize);


        using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(60) };
        http.DefaultRequestHeaders.Authorization = new AuthenticationHeaderValue("Bearer", token);
        var queuedOnly = false;

        try
        {
            var flushed = await DirectorySyncOutbox.FlushAsync(http, uri);
            if (flushed.Remaining > 0)
            {
                Console.Error.WriteLine($"AD sync postponed: {flushed.Remaining} earlier report batch(es) remain in the local outbox.");
                return 1;
            }

            using var connection = new LdapConnection(new LdapDirectoryIdentifier(server, port))
            {
                AuthType = AuthType.Negotiate,
                Credential = CredentialCache.DefaultNetworkCredentials,
                Timeout = TimeSpan.FromSeconds(90)
            };
            connection.SessionOptions.ProtocolVersion = 3;
            connection.SessionOptions.SecureSocketLayer = useLdaps;
            connection.SessionOptions.ReferralChasing = ReferralChasingOptions.None;
    
            connection.Bind();
            byte[] cookie = [];

            do
            {
                var request = new SearchRequest(
                    baseDn,
                    "(&(objectCategory=computer)(objectClass=computer))",
                    SearchScope.Subtree,
                    "cn", "sAMAccountName", "dNSHostName", "distinguishedName", "objectGUID", "description",
                    "userAccountControl", "whenCreated", "whenChanged",
                    "lastLogonTimestamp", "operatingSystem", "operatingSystemVersion", "objectSid", "uSNChanged",
                    "msDS-SiteName");
                request.Controls.Add(new PageResultRequestControl(PageSize) { Cookie = cookie });
                var response = (SearchResponse)connection.SendRequest(request);
                var pageControl = response.Controls.OfType<PageResultResponseControl>().FirstOrDefault();
                cookie = pageControl?.Cookie ?? [];

                foreach (SearchResultEntry entry in response.Entries)
                {
                    var computer = ParseComputer(entry, domain);
                    if (computer is not null) pending.Add(computer); else invalidRecords++;
                    total++;
                }

                var morePages = cookie.Length > 0;
                if (morePages)
                {
                    while (pending.Count >= UploadBatchSize)
                    {
                        var batch = pending.Take(UploadBatchSize).ToList();
                        pending.RemoveRange(0, batch.Count);
                        var delivered = await UploadAsync(http, uri, syncId, domain, baseDn, started, batch, queuedOnly, isFinal: false, isComplete: false);
                        queuedOnly |= !delivered;
                        if (delivered) uploaded += batch.Count; else queued += batch.Count;
                    }
                }
                else
                {
                    while (pending.Count > UploadBatchSize)
                    {
                        var batch = pending.Take(UploadBatchSize).ToList();
                        pending.RemoveRange(0, batch.Count);
                        queuedOnly |= !await UploadAsync(http, uri, syncId, domain, baseDn, started, batch, queuedOnly, isFinal: false, isComplete: false);
                        uploaded += batch.Count;
                    }

                    if (pending.Count > 0 || total == 0 || invalidRecords > 0)
                    {
                        var finalBatch = pending.ToList();
                        var delivered = await UploadAsync(http, uri, syncId, domain, baseDn, started, finalBatch, queuedOnly, isFinal: true, isComplete: invalidRecords == 0 && total > 0, invalidRecordCount: invalidRecords, emptyResult: total == 0);
                        queuedOnly |= !delivered;
                        if (delivered) uploaded += finalBatch.Count; else queued += finalBatch.Count;
                        pending.Clear();
                    }
                    else
                    {
                        // All records were already sent in earlier pages; send a final marker only after
                        // the complete LDAP search has returned an empty paging cookie.
                        var delivered = await UploadAsync(http, uri, syncId, domain, baseDn, started, [], queuedOnly, isFinal: true, isComplete: true);
                        queuedOnly |= !delivered;
                    }
                }
            } while (cookie.Length > 0);

            Console.WriteLine($"AD sync finished. Domain={domain}; objects={total}; uploaded={uploaded}; queued={queued}; invalid={invalidRecords}; scan_complete={invalidRecords == 0 && total > 0}; all_batches_delivered={!queuedOnly}; sync={syncId:D}");
            return invalidRecords == 0 ? 0 : 1;
        }
        catch (Exception ex)
        {
            Console.Error.WriteLine($"AD sync incomplete. No final-complete marker was sent; previously received objects will not be marked stale. {ex.Message}");
            return 1;
        }
    }

    private static DirectoryComputer? ParseComputer(SearchResultEntry entry, string domain)
    {
        var guidBytes = ReadBytes(entry, "objectGUID");
        if (guidBytes is null || guidBytes.Length != 16) return null;
        var guid = new Guid(guidBytes).ToString("D");
        var dn = ReadString(entry, "distinguishedName") ?? entry.DistinguishedName;
        if (string.IsNullOrWhiteSpace(dn)) return null;

        var sam = ReadString(entry, "sAMAccountName");
        var uac = ReadLong(entry, "userAccountControl");
        return new DirectoryComputer
        {
            DirectoryGuid = guid,
            DomainName = domain,
            DistinguishedName = dn,
            Description = ReadString(entry, "description"),
            Hostname = (sam ?? ReadString(entry, "cn"))?.TrimEnd('$'),
            DnsHostname = ReadString(entry, "dNSHostName"),
            OuPath = DeriveOu(dn),
            SiteName = ReadString(entry, "msDS-SiteName"),
            ObjectSid = ReadSid(entry, "objectSid"),
            UserAccountControl = uac,
            Enabled = uac is null ? null : (uac.Value & 2L) == 0,
            OperatingSystem = ReadString(entry, "operatingSystem"),
            OperatingSystemVersion = ReadString(entry, "operatingSystemVersion"),
            WhenCreated = NormalizeGeneralizedTime(ReadString(entry, "whenCreated")),
            WhenChanged = NormalizeGeneralizedTime(ReadString(entry, "whenChanged")),
            LastLogonTimestamp = ReadFileTime(entry, "lastLogonTimestamp"),
            UsnChanged = ReadLong(entry, "uSNChanged")
        };
    }

    private static async Task<bool> UploadAsync(HttpClient http, Uri endpoint, Guid syncId,
        string domain, string baseDn, DateTimeOffset started, IReadOnlyList<DirectoryComputer> computers,
        bool queueOnly, bool isFinal, bool isComplete, int invalidRecordCount = 0, bool emptyResult = false)
    {
        var report = new DirectoryBatch
        {
            SchemaVersion = "1.0",
            ReportId = Guid.NewGuid(),
            SyncId = syncId,
            Status = isFinal && !isComplete ? "partial" : "success",
            IsFinal = isFinal,
            IsComplete = isComplete,
            StartedAt = started,
            CompletedAt = isFinal ? DateTimeOffset.UtcNow : null,
            DomainName = domain,
            SearchBaseDn = baseDn,
            Computers = computers,
            Errors = invalidRecordCount > 0
                ? [new DirectorySyncError
                {
                    Category = "directory",
                    Collector = "LDAP",
                    Code = "INVALID_RECORDS",
                    Message = $"Skipped {invalidRecordCount} computer entries because required directory identifiers were missing or invalid."
                }]
                : emptyResult
                    ? [new DirectorySyncError
                    {
                        Category = "directory",
                        Collector = "LDAP",
                        Code = "EMPTY_RESULT",
                        Message = "The configured Search Base returned no computer objects; stale marking was suppressed."
                    }]
                    : []
        };
        var json = JsonSerializer.Serialize(report, JsonOptions);
        if (queueOnly)
        {
            DirectorySyncOutbox.Enqueue(json, report.ReportId);
            return false;
        }

        for (var attempt = 0; attempt < 5; attempt++)
        {
            try
            {
                using var content = new StringContent(json, Encoding.UTF8, "application/json");
                using var response = await http.PostAsync(endpoint, content);
                var responseText = await response.Content.ReadAsStringAsync();
                if (response.IsSuccessStatusCode) return true;
                var transient = response.StatusCode == HttpStatusCode.TooManyRequests || (int)response.StatusCode >= 500;
                if (!transient)
                    throw new InvalidOperationException($"Directory API returned HTTP {(int)response.StatusCode}: {responseText}");
                if (attempt == 4)
                {
                    DirectorySyncOutbox.Enqueue(json, report.ReportId);
                    Console.Error.WriteLine($"AD batch queued locally after HTTP {(int)response.StatusCode}.");
                    return false;
                }
                var delay = response.Headers.RetryAfter?.Delta ?? TimeSpan.FromSeconds(Math.Pow(2, attempt + 1));
                if (delay <= TimeSpan.Zero) delay = TimeSpan.FromSeconds(2);
                await Task.Delay(delay > TimeSpan.FromSeconds(30) ? TimeSpan.FromSeconds(30) : delay);
            }
            catch (Exception ex) when (ex is HttpRequestException or TaskCanceledException or IOException)
            {
                if (attempt == 4)
                {
                    DirectorySyncOutbox.Enqueue(json, report.ReportId);
                    Console.Error.WriteLine($"AD batch queued locally after transport failure: {ex.Message}");
                    return false;
                }
                await Task.Delay(TimeSpan.FromSeconds(Math.Pow(2, attempt + 1)));
            }
        }
        return false;
    }

    private static string? ReadString(SearchResultEntry entry, string name)
    {
        if (!entry.Attributes.Contains(name) || entry.Attributes[name].Count == 0) return null;
        return entry.Attributes[name][0]?.ToString();
    }

    private static byte[]? ReadBytes(SearchResultEntry entry, string name)
    {
        if (!entry.Attributes.Contains(name) || entry.Attributes[name].Count == 0) return null;
        return entry.Attributes[name][0] as byte[];
    }

    private static long? ReadLong(SearchResultEntry entry, string name)
    {
        var text = ReadString(entry, name);
        if (long.TryParse(text, NumberStyles.Integer, CultureInfo.InvariantCulture, out var value)) return value;
        var bytes = ReadBytes(entry, name);
        if (bytes is { Length: > 0 and <= 8 })
        {
            var padded = new byte[8];
            Array.Copy(bytes, padded, bytes.Length);
            return BitConverter.ToInt64(padded, 0);
        }
        return null;
    }

    private static string? ReadSid(SearchResultEntry entry, string name)
    {
        var bytes = ReadBytes(entry, name);
        if (bytes is null || bytes.Length == 0) return null;
        try { return new SecurityIdentifier(bytes, 0).Value; }
        catch (ArgumentException) { return null; }
    }

    private static string? ReadFileTime(SearchResultEntry entry, string name)
    {
        var value = ReadLong(entry, name);
        if (value is null or <= 0) return null;
        try { return DateTimeOffset.FromFileTime(value.Value).UtcDateTime.ToString("O", CultureInfo.InvariantCulture); }
        catch (ArgumentOutOfRangeException) { return null; }
    }

    private static string? NormalizeGeneralizedTime(string? value)
    {
        if (string.IsNullOrWhiteSpace(value)) return null;
        if (DateTimeOffset.TryParseExact(value, new[] { "yyyyMMddHHmmss.FFFFFFF'Z'", "yyyyMMddHHmmss'Z'", "O" },
            CultureInfo.InvariantCulture, DateTimeStyles.AssumeUniversal | DateTimeStyles.AdjustToUniversal, out var parsed))
            return parsed.ToString("O", CultureInfo.InvariantCulture);
        if (DateTimeOffset.TryParse(value, CultureInfo.InvariantCulture, DateTimeStyles.AssumeUniversal | DateTimeStyles.AdjustToUniversal, out parsed))
            return parsed.ToString("O", CultureInfo.InvariantCulture);
        return null;
    }

    private static string? DeriveOu(string dn)
    {
        var escaped = false;
        for (var index = 0; index < dn.Length; index++)
        {
            var current = dn[index];
            if (escaped) { escaped = false; continue; }
            if (current == '\\') { escaped = true; continue; }
            if (current != ',') continue;
            var suffix = dn[(index + 1)..].Trim();
            return suffix.StartsWith("OU=", StringComparison.OrdinalIgnoreCase)
                || suffix.StartsWith("DC=", StringComparison.OrdinalIgnoreCase) ? suffix : null;
        }
        return null;
    }

    private sealed class DirectoryBatch
    {
        [JsonPropertyName("schema_version")] public string SchemaVersion { get; init; } = "1.0";
        [JsonPropertyName("report_id")] public Guid ReportId { get; init; }
        [JsonPropertyName("sync_id")] public Guid SyncId { get; init; }
        [JsonPropertyName("status")] public string Status { get; init; } = "success";
        [JsonPropertyName("is_final")] public bool IsFinal { get; init; }
        [JsonPropertyName("is_complete")] public bool IsComplete { get; init; }
        [JsonPropertyName("started_at")] public DateTimeOffset StartedAt { get; init; }
        [JsonPropertyName("completed_at")] public DateTimeOffset? CompletedAt { get; init; }
        [JsonPropertyName("domain_name")] public string DomainName { get; init; } = "";
        [JsonPropertyName("search_base_dn")] public string SearchBaseDn { get; init; } = "";
        [JsonPropertyName("computers")] public IReadOnlyList<DirectoryComputer> Computers { get; init; } = [];
        [JsonPropertyName("errors")] public IReadOnlyList<DirectorySyncError> Errors { get; init; } = [];
    }

    private sealed class DirectorySyncError
    {
        [JsonPropertyName("category")] public string Category { get; init; } = "";
        [JsonPropertyName("collector")] public string Collector { get; init; } = "";
        [JsonPropertyName("code")] public string Code { get; init; } = "";
        [JsonPropertyName("message")] public string Message { get; init; } = "";
    }

    private sealed class DirectoryComputer
    {
        [JsonPropertyName("directory_guid")] public string DirectoryGuid { get; init; } = "";
        [JsonPropertyName("domain_name")] public string DomainName { get; init; } = "";
        [JsonPropertyName("distinguished_name")] public string DistinguishedName { get; init; } = "";
        [JsonPropertyName("description")] public string? Description { get; init; }
        [JsonPropertyName("hostname")] public string? Hostname { get; init; }
        [JsonPropertyName("dns_hostname")] public string? DnsHostname { get; init; }
        [JsonPropertyName("ou_path")] public string? OuPath { get; init; }
        [JsonPropertyName("site_name")] public string? SiteName { get; init; }
        [JsonPropertyName("object_sid")] public string? ObjectSid { get; init; }
        [JsonPropertyName("user_account_control")] public long? UserAccountControl { get; init; }
        [JsonPropertyName("enabled")] public bool? Enabled { get; init; }
        [JsonPropertyName("operating_system")] public string? OperatingSystem { get; init; }
        [JsonPropertyName("operating_system_version")] public string? OperatingSystemVersion { get; init; }
        [JsonPropertyName("when_created")] public string? WhenCreated { get; init; }
        [JsonPropertyName("when_changed")] public string? WhenChanged { get; init; }
        [JsonPropertyName("last_logon_timestamp")] public string? LastLogonTimestamp { get; init; }
        [JsonPropertyName("usn_changed")] public long? UsnChanged { get; init; }
    }
}
