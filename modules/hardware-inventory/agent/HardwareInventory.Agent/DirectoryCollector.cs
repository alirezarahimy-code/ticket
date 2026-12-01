using System.DirectoryServices.Protocols;
using System.Management;
using System.Net.Sockets;
namespace HardwareInventory.Agent;

public sealed class DirectoryCollector
{
    public object Collect(Dictionary<string, object?> computer)
    {
        var joined = string.Equals(computer.GetValueOrDefault("PartOfDomain")?.ToString(), "True", StringComparison.OrdinalIgnoreCase);
        var domain = computer.GetValueOrDefault("Domain")?.ToString()?.Trim() ?? "";
        if (!joined || domain.Length == 0)
            return new { status = "not_domain_joined", domain = (string?)null, distinguished_name = (string?)null, organizational_unit = (string?)null, object_guid = (string?)null, operating_system = (string?)null, operating_system_version = (string?)null, last_changed = (string?)null, member_of = Array.Empty<string>(), applied_gpos = Array.Empty<object>() };

        try
        {
            using var connection = new LdapConnection(new LdapDirectoryIdentifier(domain));
            connection.AuthType = AuthType.Negotiate;
            connection.Timeout = TimeSpan.FromSeconds(8);
            connection.SessionOptions.ProtocolVersion = 3;
            connection.SessionOptions.Signing = true;
            connection.SessionOptions.Sealing = true;
            connection.SessionOptions.ReferralChasing = ReferralChasingOptions.All;
            connection.Bind();

            var root = (SearchResponse)connection.SendRequest(new SearchRequest("", "(objectClass=*)", SearchScope.Base, "defaultNamingContext"));
            var namingContext = root.Entries.Count > 0 ? root.Entries[0].Attributes["defaultNamingContext"]?[0]?.ToString() ?? "" : "";
            var hostname = computer.GetValueOrDefault("DNSHostName")?.ToString()
                ?? computer.GetValueOrDefault("Name")?.ToString() ?? Environment.MachineName;
            var filter = "(&(objectCategory=computer)(sAMAccountName=" + EscapeFilter(hostname.Split('.')[0] + "$") + "))";
            var response = (SearchResponse)connection.SendRequest(new SearchRequest(namingContext, filter, SearchScope.Subtree,
                "distinguishedName", "objectGUID", "operatingSystem", "operatingSystemVersion", "whenChanged", "lastLogonTimestamp", "description", "memberOf"));
            if (response.Entries.Count == 0)
                return new { status = "connected_computer_object_not_found", domain, naming_context = namingContext, distinguished_name = (string?)null, organizational_unit = (string?)null, object_guid = (string?)null, operating_system = (string?)null, operating_system_version = (string?)null, last_changed = (string?)null, last_logon = (string?)null, description = (string?)null, last_seen = (string?)null, scanned_at = DateTimeOffset.UtcNow, online = false, member_of = Array.Empty<string>(), applied_gpos = ReadAppliedGpos() };

            var entry = response.Entries[0];
            var dn = Value(entry, "distinguishedName");
            var objectGuid = entry.Attributes["objectGUID"]?.Count > 0 && entry.Attributes["objectGUID"][0] is byte[] guidBytes
                ? new Guid(guidBytes).ToString()
                : "";
            var groups = Values(entry, "memberOf");
            return new
            {
                status = "synchronized",
                domain,
                naming_context = namingContext,
                distinguished_name = dn,
                organizational_unit = string.Join(",", dn.Split(',').Where(x => x.StartsWith("OU=", StringComparison.OrdinalIgnoreCase))),
                object_guid = objectGuid,
                operating_system = Value(entry, "operatingSystem"),
                operating_system_version = Value(entry, "operatingSystemVersion"),
                last_changed = Value(entry, "whenChanged"),
                last_logon = FileTimeValue(entry, "lastLogonTimestamp"),
                description = Value(entry, "description"),
                last_seen = DateTimeOffset.UtcNow,
                scanned_at = DateTimeOffset.UtcNow,
                online = true,
                member_of = groups,
                applied_gpos = ReadAppliedGpos()
            };
        }
        catch (Exception ex) when (ex is LdapException or DirectoryOperationException or SocketException or UnauthorizedAccessException or TimeoutException)
        {
            return new { status = "unavailable", domain, error = ex.GetType().Name, distinguished_name = (string?)null, organizational_unit = (string?)null, object_guid = (string?)null, operating_system = (string?)null, operating_system_version = (string?)null, last_changed = (string?)null, last_logon = (string?)null, description = (string?)null, last_seen = (string?)null, scanned_at = DateTimeOffset.UtcNow, online = false, member_of = Array.Empty<string>(), applied_gpos = Array.Empty<object>() };
        }
    }

    private static string? FileTimeValue(SearchResultEntry entry, string name)
    {
        var raw = Value(entry, name);
        if (!long.TryParse(raw, out var fileTime) || fileTime <= 0) return null;
        try { return DateTimeOffset.FromFileTime(fileTime).ToString("O"); }
        catch (ArgumentOutOfRangeException) { return null; }
    }

    private static string Value(SearchResultEntry entry, string name) =>
        entry.Attributes[name]?.Count > 0 ? entry.Attributes[name][0]?.ToString() ?? "" : "";

    private static string[] Values(SearchResultEntry entry, string name)
    {
        var attribute = entry.Attributes[name];
        if (attribute is null) return Array.Empty<string>();
        return attribute.GetValues(typeof(string)).Cast<string>().ToArray();
    }

    private static string EscapeFilter(string value) => value
        .Replace("\\", "\\5c", StringComparison.Ordinal)
        .Replace("*", "\\2a", StringComparison.Ordinal)
        .Replace("(", "\\28", StringComparison.Ordinal)
        .Replace(")", "\\29", StringComparison.Ordinal)
        .Replace("\0", "\\00", StringComparison.Ordinal);

    private static object[] ReadAppliedGpos()
    {
        var result = new List<object>();
        try
        {
            var scope = new ManagementScope(@"\\.\root\rsop\computer");
            scope.Connect();
            using var search = new ManagementObjectSearcher(scope, new ObjectQuery("SELECT name,guid,id,fileSystemPath FROM RSOP_GPO"), new System.Management.EnumerationOptions { Timeout = TimeSpan.FromSeconds(8), ReturnImmediately = true, Rewindable = false });
            using var rows = search.Get();
            foreach (ManagementObject item in rows)
            using (item)
                result.Add(new { name = item["name"]?.ToString(), guid = item["guid"]?.ToString(), id = item["id"]?.ToString(), path = item["fileSystemPath"]?.ToString() });
        }
        catch (ManagementException) { }
        catch (UnauthorizedAccessException) { }
        return result.ToArray();
    }
}
