using Microsoft.Win32;

namespace HardwareInventory.Agent;

/// <summary>
/// Two fields of the profile cannot be filled from WMI alone:
/// graphics memory (Win32_VideoController.AdapterRAM is a uint32 that overflows to
/// 0xFFFFFFFF above 4 GiB) and antivirus on Windows Server (the SecurityCenter2
/// namespace does not exist there). Both are recovered here so the profile keeps
/// the same values the PowerShell collector produces.
/// </summary>
internal static class InventoryEnrichment
{
    private const string DisplayClassKey = @"SYSTEM\CurrentControlSet\Control\Class\{4d36e968-e325-11ce-bfc1-08002be10318}";

    public static void ApplyGpuMemory(List<Dictionary<string, object?>> gpus)
    {
        if (gpus.Count == 0) return;
        try
        {
            var sizes = new Dictionary<string, long>(StringComparer.OrdinalIgnoreCase);
            using var classKey = Registry.LocalMachine.OpenSubKey(DisplayClassKey);
            if (classKey == null) return;
            foreach (var subName in classKey.GetSubKeyNames())
            {
                using var adapterKey = classKey.OpenSubKey(subName);
                if (adapterKey == null) continue;
                if (adapterKey.GetValue("DriverDesc") is not string description || description.Trim().Length == 0) continue;
                long bytes = adapterKey.GetValue("HardwareInformation.qwMemorySize") switch
                {
                    long l when l > 0 => l,
                    int i when i > 0 => i,
                    byte[] raw when raw.Length >= 8 => BitConverter.ToInt64(raw, 0),
                    _ => 0
                };
                if (bytes > 0) sizes[description.Trim()] = bytes;
            }
            if (sizes.Count == 0) return;
            foreach (var row in gpus)
            {
                var name = (row.TryGetValue("Name", out var rawName) ? rawName?.ToString() ?? "" : "").Trim();
                if (name.Length == 0) continue;
                if (sizes.TryGetValue(name, out var exact)) { row["MemoryBytes"] = exact; continue; }
                foreach (var pair in sizes)
                {
                    if (pair.Key.Contains(name, StringComparison.OrdinalIgnoreCase) || name.Contains(pair.Key, StringComparison.OrdinalIgnoreCase))
                    {
                        row["MemoryBytes"] = pair.Value;
                        break;
                    }
                }
            }
        }
        catch (Exception ex) when (ex is System.Security.SecurityException or UnauthorizedAccessException or IOException)
        {
            // The profile simply falls back to the WMI value; nothing else to do.
        }
    }

    public static List<Dictionary<string, object?>> DefenderFallback(IDictionary<string, object?> status)
    {
        const string key = "root/SecurityCenter2|AntiVirusProduct";
        var rows = new List<Dictionary<string, object?>>();
        var attemptedAt = DateTimeOffset.UtcNow.ToString("O");
        try
        {
            var scope = new System.Management.ManagementScope(@"\\.\root\Microsoft\Windows\Defender");
            scope.Connect();
            using var searcher = new System.Management.ManagementObjectSearcher(
                scope,
                new System.Management.ObjectQuery("SELECT AntivirusEnabled,RealTimeProtectionEnabled FROM MSFT_MpComputerStatus"))
            { Options = new System.Management.EnumerationOptions { Timeout = TimeSpan.FromSeconds(15), ReturnImmediately = true } };
            using var result = searcher.Get();
            foreach (System.Management.ManagementBaseObject item in result)
            {
                using (item)
                {
                    var enabled = item["AntivirusEnabled"] is bool antivirusEnabled && antivirusEnabled;
                    var realtime = item["RealTimeProtectionEnabled"] is bool realtimeEnabled && realtimeEnabled;
                    if (!enabled && !realtime) continue;
                    rows.Add(new Dictionary<string, object?>(StringComparer.OrdinalIgnoreCase)
                    {
                        ["displayName"] = "Microsoft Defender Antivirus",
                        ["productState"] = null,
                        ["pathToSignedProductExe"] = null,
                        ["source"] = "defender"
                    });
                }
            }
        }
        catch (Exception ex) when (ex is System.Management.ManagementException or UnauthorizedAccessException or InvalidOperationException)
        {
            return rows;
        }
        if (rows.Count > 0)
        {
            status[key] = new { attempted = true, ok = true, count = rows.Count, last_attempt_at = attemptedAt, last_success_at = DateTimeOffset.UtcNow.ToString("O"), error = (string?)null, source = "defender" };
        }
        return rows;
    }
}
