using System.Management;
using System.Net.Http.Headers;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.Json.Serialization;

namespace Ticket.HardwareInventory.Agent;

internal static class Program
{
    private const string AgentVersion = "0.1.0";
    private static readonly JsonSerializerOptions JsonOptions = new(JsonSerializerDefaults.Web)
    {
        DefaultIgnoreCondition = JsonIgnoreCondition.WhenWritingNull
    };

    public static async Task<int> Main(string[] args)
    {
        if (args.Any(arg => string.Equals(arg, "--dpapi-self-test", StringComparison.OrdinalIgnoreCase)))
        {
            var success = WindowsDpapi.SelfTest();
            Console.WriteLine(success ? "Windows DPAPI round-trip succeeded." : "Windows DPAPI round-trip failed.");
            return success ? 0 : 1;
        }
        if (args.Any(arg => string.Equals(arg, "--protect-token", StringComparison.OrdinalIgnoreCase)))
            return AgentConfiguration.ProtectTokenFromEnvironment();
        if (args.Any(arg => string.Equals(arg, "--service", StringComparison.OrdinalIgnoreCase)))
            return await InventoryServiceHost.RunAsync(args);
        if (args.Any(arg => string.Equals(arg, "--sync-ad", StringComparison.OrdinalIgnoreCase)))
            return await DirectorySyncClient.RunAsync();
        return await RunInventoryAsync();
    }

    internal static async Task<int> RunInventoryAsync()
    {
        var endpoint = Environment.GetEnvironmentVariable("TICKET_INVENTORY_URL")?.Trim();
        var token = AgentConfiguration.ReadToken();
        if (string.IsNullOrWhiteSpace(endpoint) || string.IsNullOrWhiteSpace(token))
        {
            Console.Error.WriteLine("Set TICKET_INVENTORY_URL and TICKET_INVENTORY_TOKEN environment variables.");
            return 2;
        }
        if (!Uri.TryCreate(endpoint, UriKind.Absolute, out var uri) || uri.Scheme != Uri.UriSchemeHttps)
        {
            Console.Error.WriteLine("Inventory endpoint must be an absolute HTTPS URL.");
            return 2;
        }
        if (token.Length != 64 || !token.All(Uri.IsHexDigit))
        {
            Console.Error.WriteLine("Agent token must be a 64-character hexadecimal value.");
            return 2;
        }

        var started = DateTimeOffset.UtcNow;
        var errors = new List<CollectionError>();
        var statuses = new Dictionary<string, CollectionStatus>();
        var components = new Dictionary<string, List<Dictionary<string, object?>>>();
        var system = ReadSingle("SELECT Manufacturer, Model, Name, Domain, DNSHostName, TotalPhysicalMemory FROM Win32_ComputerSystem", errors, "system");
        var os = ReadSingle("SELECT Caption, Version, OSArchitecture FROM Win32_OperatingSystem", errors, "os");
        var bios = ReadSingle("SELECT SerialNumber, SMBIOSBIOSVersion, Manufacturer, ReleaseDate FROM Win32_BIOS", errors, "bios");
        var board = ReadSingle("SELECT Manufacturer, Product, SerialNumber, Version FROM Win32_BaseBoard", errors, "motherboard");
        var chassis = ReadSingle("SELECT Manufacturer, Model, SerialNumber, SMBIOSAssetTag, ChassisTypes FROM Win32_SystemEnclosure", errors, "chassis");
        var product = ReadSingle("SELECT UUID, IdentifyingNumber, Name FROM Win32_ComputerSystemProduct", errors, "system");
        var hostname = Environment.MachineName;

        var identifiers = new Dictionary<string, string?>
        {
            ["smbios_uuid"] = Clean(product?.GetValueOrDefault("UUID")?.ToString()),
            ["system_serial"] = Clean(bios?.GetValueOrDefault("SerialNumber")?.ToString()) ?? Clean(chassis?.GetValueOrDefault("SerialNumber")?.ToString()) ?? Clean(product?.GetValueOrDefault("IdentifyingNumber")?.ToString()),
            ["chassis_serial"] = Clean(chassis?.GetValueOrDefault("SerialNumber")?.ToString()),
            ["board_serial"] = Clean(board?.GetValueOrDefault("SerialNumber")?.ToString()),
            ["bios_serial"] = Clean(bios?.GetValueOrDefault("SerialNumber")?.ToString()),
        };
        var systemRows = new List<Dictionary<string, object?>>();
        if (system is not null) systemRows.Add(ToComponent(system, "system"));
        components["system"] = systemRows;
        statuses["system"] = Status(system is not null, system is not null);
        components["bios"] = bios is null ? [] : [ToComponent(bios, "bios")];
        statuses["bios"] = Status(bios is not null, bios is not null);
        components["motherboard"] = board is null ? [] : [ToComponent(board, "motherboard")];
        statuses["motherboard"] = Status(board is not null, board is not null);
        components["chassis"] = chassis is null ? [] : [ToComponent(chassis, "chassis")];
        statuses["chassis"] = Status(chassis is not null, chassis is not null);
        components["os"] = os is null ? [] : [ToComponent(os, "os")];
        statuses["os"] = Status(os is not null, os is not null);

        Collect("cpu", "SELECT DeviceID, Name, Manufacturer, NumberOfCores, NumberOfLogicalProcessors, MaxClockSpeed, ProcessorId, SocketDesignation FROM Win32_Processor",
            new[] { "DeviceID", "Name", "Manufacturer", "NumberOfCores", "NumberOfLogicalProcessors", "MaxClockSpeed", "ProcessorId", "SocketDesignation" }, components, statuses, errors);
        Collect("memory", "SELECT DeviceLocator, BankLabel, Capacity, Manufacturer, PartNumber, SerialNumber, Speed, ConfiguredClockSpeed, SMBIOSMemoryType, MemoryType, FormFactor FROM Win32_PhysicalMemory",
            new[] { "DeviceLocator", "BankLabel", "Capacity", "Manufacturer", "PartNumber", "SerialNumber", "Speed", "ConfiguredClockSpeed", "SMBIOSMemoryType", "MemoryType", "FormFactor" }, components, statuses, errors);
        EnrichMemory(components, statuses, errors);
        Collect("storage", "SELECT Index, DeviceID, Model, SerialNumber, FirmwareRevision, InterfaceType, MediaType, Size, Status, PNPDeviceID FROM Win32_DiskDrive",
            new[] { "Index", "DeviceID", "Model", "SerialNumber", "FirmwareRevision", "InterfaceType", "MediaType", "Size", "Status", "PNPDeviceID" }, components, statuses, errors);
        EnrichStorage(components, statuses, errors);
        CollectPartitions(components, statuses, errors);
        Collect("network", "SELECT GUID, MACAddress, Description, Name, Manufacturer, NetConnectionID, Speed, AdapterType, PNPDeviceID FROM Win32_NetworkAdapter WHERE PhysicalAdapter = TRUE",
            new[] { "GUID", "MACAddress", "Description", "Name", "Manufacturer", "NetConnectionID", "Speed", "AdapterType", "PNPDeviceID" }, components, statuses, errors);
        if (components.TryGetValue("network", out var networkRows)) identifiers["mac_address"] = networkRows.Select(row => Clean(row.GetValueOrDefault("MACAddress")?.ToString())).FirstOrDefault(value => value is not null);
        Collect("gpu", "SELECT PNPDeviceID, Name, AdapterCompatibility, VideoProcessor, AdapterRAM, DriverVersion, VideoModeDescription FROM Win32_VideoController",
            new[] { "PNPDeviceID", "Name", "AdapterCompatibility", "VideoProcessor", "AdapterRAM", "DriverVersion", "VideoModeDescription" }, components, statuses, errors);
        CollectMonitors(components, statuses, errors);
        Collect("optical", "SELECT DeviceID, Name, Manufacturer, MediaType, PNPDeviceID FROM Win32_CDROMDrive",
            new[] { "DeviceID", "Name", "Manufacturer", "MediaType", "PNPDeviceID" }, components, statuses, errors);
        Collect("tpm", "SELECT IsEnabled_InitialValue, IsActivated_InitialValue, IsOwned_InitialValue, ManufacturerId, ManufacturerVersion, SpecVersion FROM Win32_Tpm",
            new[] { "IsEnabled_InitialValue", "IsActivated_InitialValue", "IsOwned_InitialValue", "ManufacturerId", "ManufacturerVersion", "SpecVersion" }, components, statuses, errors, @"ROOT\CIMV2\Security\MicrosoftTpm");
        Collect("usb", "SELECT DeviceID, PNPDeviceID, Name, Manufacturer, Service, Status, ClassGuid FROM Win32_PnPEntity WHERE DeviceID LIKE 'USB%'",
            new[] { "DeviceID", "PNPDeviceID", "Name", "Manufacturer", "Service", "Status", "ClassGuid" }, components, statuses, errors);
        Collect("printers", "SELECT DeviceID, Name, DriverName, PortName, Default, Network, Shared, PrinterStatus, WorkOffline FROM Win32_Printer",
            new[] { "DeviceID", "Name", "DriverName", "PortName", "Default", "Network", "Shared", "PrinterStatus", "WorkOffline" }, components, statuses, errors);
        Collect("battery", "SELECT DeviceID, Name, Chemistry, DesignCapacity, DesignVoltage, EstimatedChargeRemaining, BatteryStatus FROM Win32_Battery",
            new[] { "DeviceID", "Name", "Chemistry", "DesignCapacity", "DesignVoltage", "EstimatedChargeRemaining", "BatteryStatus" }, components, statuses, errors);

        var report = new InventoryReport
        {
            SchemaVersion = "1.0",
            ReportId = Guid.NewGuid(),
            AgentVersion = AgentVersion,
            Status = errors.Count == 0 ? "success" : "partial",
            StartedAt = started,
            CompletedAt = DateTimeOffset.UtcNow,
            Hostname = hostname,
            Fqdn = BuildFqdn(Clean(system?.GetValueOrDefault("DNSHostName")?.ToString()), Clean(system?.GetValueOrDefault("Domain")?.ToString())),
            DomainName = Clean(system?.GetValueOrDefault("Domain")?.ToString()),
            Manufacturer = Clean(system?.GetValueOrDefault("Manufacturer")?.ToString()),
            Model = Clean(system?.GetValueOrDefault("Model")?.ToString()),
            OsName = Clean(os?.GetValueOrDefault("Caption")?.ToString()),
            OsVersion = Clean(os?.GetValueOrDefault("Version")?.ToString()),
            OsArchitecture = Clean(os?.GetValueOrDefault("OSArchitecture")?.ToString()),
            Identifiers = identifiers,
            CollectionStatus = statuses,
            Components = components,
            Errors = errors
        };

        var json = JsonSerializer.Serialize(report, JsonOptions);
        using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(45) };
        http.DefaultRequestHeaders.Authorization = new AuthenticationHeaderValue("Bearer", token);

        // Drain older reports first so a recovered connection can free local queue capacity.
        try
        {
            var previous = await ReportOutbox.FlushAsync(http, uri);
            if (previous.Sent > 0) Console.WriteLine($"Previously queued reports sent: {previous.Sent}");
        }
        catch (Exception ex)
        {
            Console.Error.WriteLine($"Previous outbox flush deferred: {ex.Message}");
        }

        try
        {
            var queuedPath = ReportOutbox.Enqueue(json, report.ReportId);
            Console.WriteLine($"Report queued locally: {Path.GetFileName(queuedPath)}");
        }
        catch (Exception ex)
        {
            Console.Error.WriteLine($"Unable to persist inventory report locally: {ex.Message}");
            return 1;
        }

        try
        {
            var result = await ReportOutbox.FlushAsync(http, uri);
            Console.WriteLine($"Inventory upload completed. Sent={result.Sent}; pending={result.Remaining}");
            return result.Remaining == 0 ? 0 : 1;
        }
        catch (Exception ex)
        {
            Console.Error.WriteLine($"Inventory outbox flush failed; queued report is retained: {ex.Message}");
            return 1;
        }
    }

    private static void CollectPartitions(IDictionary<string, List<Dictionary<string, object?>>> components,
        IDictionary<string, CollectionStatus> statuses, ICollection<CollectionError> errors)
    {
        try
        {
            var rows = Query("SELECT DiskIndex, Index, Name, Type, Size, BootPartition, PrimaryPartition, StartingOffset FROM Win32_DiskPartition",
                new[] { "DiskIndex", "Index", "Name", "Type", "Size", "BootPartition", "PrimaryPartition", "StartingOffset" }, @"ROOT\CIMV2");
            foreach (var row in rows)
            {
                row["type"] = "partition";
                var diskIndex = row.GetValueOrDefault("DiskIndex")?.ToString() ?? "0";
                var partitionIndex = row.GetValueOrDefault("Index")?.ToString() ?? "0";
                row["component_key"] = $"{diskIndex}:{partitionIndex}";
                row["partition_style"] = MarcoHardwareHelpers.PartitionStyle(row.GetValueOrDefault("Type")?.ToString());
            }
            components["partitions"] = rows;
            statuses["partitions"] = Status(true, true);
        }
        catch (Exception ex)
        {
            components["partitions"] = [];
            statuses["partitions"] = Status(false, false);
            errors.Add(new CollectionError { Category = "partitions", Collector = "WMI", Code = ex.GetType().Name, Message = Limit(ex.Message, 900) });
        }
    }

    private static void CollectMonitors(IDictionary<string, List<Dictionary<string, object?>>> components,
        IDictionary<string, CollectionStatus> statuses, ICollection<CollectionError> errors)
    {
        try
        {
            var rows = Query("SELECT InstanceName, Active, ManufacturerName, ProductCodeID, SerialNumberID, UserFriendlyName, WeekOfManufacture, YearOfManufacture FROM WmiMonitorID",
                new[] { "InstanceName", "Active", "ManufacturerName", "ProductCodeID", "SerialNumberID", "UserFriendlyName", "WeekOfManufacture", "YearOfManufacture" }, @"ROOT\WMI");
            foreach (var row in rows)
            {
                row["type"] = "monitor";
                row["component_key"] = row.GetValueOrDefault("InstanceName")?.ToString() ?? ComponentKey("monitor", row);
                row["manufacturer"] = DecodeEdidString(row.GetValueOrDefault("ManufacturerName"));
                row["product_code"] = DecodeEdidString(row.GetValueOrDefault("ProductCodeID"));
                row["serial_number"] = DecodeEdidString(row.GetValueOrDefault("SerialNumberID"));
                row["display_name"] = DecodeEdidString(row.GetValueOrDefault("UserFriendlyName"));
            }
            components["monitor"] = rows;
            statuses["monitor"] = Status(true, true);
        }
        catch (Exception ex)
        {
            components["monitor"] = [];
            statuses["monitor"] = Status(false, false);
            errors.Add(new CollectionError { Category = "monitor", Collector = "WMI", Code = ex.GetType().Name, Message = Limit(ex.Message, 900) });
        }
    }

    private static string? DecodeEdidString(object? value)
    {
        if (value is null) return null;
        var raw = value.ToString();
        if (string.IsNullOrWhiteSpace(raw)) return null;
        var chars = raw.Split(',', StringSplitOptions.RemoveEmptyEntries)
            .Select(part => ushort.TryParse(part.Trim(), out var code) ? (char)code : '\0')
            .TakeWhile(ch => ch != '\0')
            .ToArray();
        var decoded = new string(chars).Trim();
        return string.IsNullOrWhiteSpace(decoded) ? null : decoded;
    }

    private static void EnrichMemory(IDictionary<string, List<Dictionary<string, object?>>> components,
        IDictionary<string, CollectionStatus> statuses, ICollection<CollectionError> errors)
    {
        try
        {
            components.TryGetValue("memory", out var memoryRows);
            var modules = memoryRows ?? [];
            long installed = 0;
            foreach (var module in modules)
            {
                var bytes = ToUInt64(module.GetValueOrDefault("Capacity"));
                if (bytes is > 0 and <= long.MaxValue) installed += (long)bytes.Value;
                var type = ToInt(module.GetValueOrDefault("SMBIOSMemoryType")) ?? ToInt(module.GetValueOrDefault("MemoryType"));
                module["memory_type_name"] = MarcoHardwareHelpers.DescribeMemoryType(type);
                module["form_factor_name"] = MarcoHardwareHelpers.DescribeFormFactor(ToInt(module.GetValueOrDefault("FormFactor")));
            }
            List<Dictionary<string, object?>> arrays;
            try
            {
                arrays = Query("SELECT MemoryDevices, MaxCapacity, MaxCapacityEx FROM Win32_PhysicalMemoryArray", new[] { "MemoryDevices", "MaxCapacity", "MaxCapacityEx" }, @"ROOT\CIMV2");
            }
            catch
            {
                arrays = Query("SELECT MemoryDevices, MaxCapacity FROM Win32_PhysicalMemoryArray", new[] { "MemoryDevices", "MaxCapacity" }, @"ROOT\CIMV2");
            }
            ulong maxKb = 0;
            var slots = 0;
            foreach (var array in arrays)
            {
                slots += ToInt(array.GetValueOrDefault("MemoryDevices")) ?? 0;
                var kb = ToUInt64(array.GetValueOrDefault("MaxCapacityEx"));
                if (kb is null or 0)
                {
                    kb = ToUInt64(array.GetValueOrDefault("MaxCapacity"));
                    if (kb == MarcoHardwareHelpers.MaxCapacityPlaceholder) kb = null;
                }
                maxKb += kb ?? 0;
            }
            components["memory_platform"] = [new Dictionary<string, object?>
            {
                ["component_key"] = "memory-platform",
                ["type"] = "memory_platform",
                ["slots_total"] = slots > 0 ? slots : modules.Count,
                ["slots_used"] = modules.Count,
                ["max_capacity_bytes"] = MarcoHardwareHelpers.SanitizeMaxMemory(maxKb, installed)
            }];
            statuses["memory_platform"] = Status(true, true);
        }
        catch (Exception ex)
        {
            statuses["memory_platform"] = Status(false, false);
            errors.Add(new CollectionError { Category = "memory_platform", Collector = "WMI", Code = ex.GetType().Name, Message = Limit(ex.Message, 900) });
        }
    }

    private static void EnrichStorage(IDictionary<string, List<Dictionary<string, object?>>> components,
        IDictionary<string, CollectionStatus> statuses, ICollection<CollectionError> errors)
    {
        components.TryGetValue("storage", out var storageRows);
        var disks = storageRows ?? [];
        try
        {
            var physical = Query("SELECT DeviceId, SerialNumber, MediaType, BusType, HealthStatus, FirmwareVersion, Size FROM MSFT_PhysicalDisk",
                new[] { "DeviceId", "SerialNumber", "MediaType", "BusType", "HealthStatus", "FirmwareVersion", "Size" }, @"ROOT\Microsoft\Windows\Storage");
            foreach (var item in physical)
            {
                var id = item.GetValueOrDefault("DeviceId")?.ToString();
                var serial = item.GetValueOrDefault("SerialNumber")?.ToString()?.Trim();
                var disk = disks.FirstOrDefault(d =>
                    (!string.IsNullOrWhiteSpace(id) && string.Equals(d.GetValueOrDefault("Index")?.ToString(), id, StringComparison.OrdinalIgnoreCase)) ||
                    (!string.IsNullOrWhiteSpace(serial) && string.Equals(d.GetValueOrDefault("SerialNumber")?.ToString()?.Trim(), serial, StringComparison.OrdinalIgnoreCase)));
                if (disk is null) continue;
                disk["media_type_enriched"] = MarcoHardwareHelpers.DescribeMediaType(ToInt(item.GetValueOrDefault("MediaType")));
                disk["bus_type_enriched"] = MarcoHardwareHelpers.DescribeBusType(ToInt(item.GetValueOrDefault("BusType")));
                disk["health_status"] = MarcoHardwareHelpers.DescribeHealth(ToInt(item.GetValueOrDefault("HealthStatus")));
                disk["firmware_enriched"] = item.GetValueOrDefault("FirmwareVersion");
            }
            statuses["storage_enrichment"] = Status(true, true);
        }
        catch (Exception ex)
        {
            statuses["storage_enrichment"] = Status(false, false);
            errors.Add(new CollectionError { Category = "storage_enrichment", Collector = "WMI", Code = ex.GetType().Name, Message = Limit(ex.Message, 900) });
        }

        try
        {
            var counters = Query("SELECT DeviceId, Temperature, Wear, PowerOnHours FROM MSFT_StorageReliabilityCounter",
                new[] { "DeviceId", "Temperature", "Wear", "PowerOnHours" }, @"ROOT\Microsoft\Windows\Storage");
            foreach (var counter in counters)
            {
                var id = counter.GetValueOrDefault("DeviceId")?.ToString();
                var disk = disks.FirstOrDefault(d => string.Equals(d.GetValueOrDefault("Index")?.ToString(), id, StringComparison.OrdinalIgnoreCase));
                if (disk is null) continue;
                var temperature = ToInt(counter.GetValueOrDefault("Temperature"));
                var wear = ToInt(counter.GetValueOrDefault("Wear"));
                var hours = ToInt(counter.GetValueOrDefault("PowerOnHours"));
                disk["temperature_c"] = temperature is > 0 and < 150 ? temperature : null;
                disk["wear_percent"] = wear is >= 0 and <= 100 ? wear : null;
                disk["power_on_hours"] = hours is > 0 ? hours : null;
            }
        }
        catch (Exception ex)
        {
            errors.Add(new CollectionError { Category = "storage_enrichment", Collector = "WMI", Code = ex.GetType().Name, Message = Limit(ex.Message, 900) });
        }

        try
        {
            var predict = Query("SELECT InstanceName, PredictFailure FROM MSStorageDriver_FailurePredictStatus",
                new[] { "InstanceName", "PredictFailure" }, @"ROOT\WMI");
            foreach (var prediction in predict)
            {
                var instance = prediction.GetValueOrDefault("InstanceName")?.ToString();
                var disk = disks.FirstOrDefault(d => !string.IsNullOrWhiteSpace(instance) &&
                    (instance.Contains(d.GetValueOrDefault("PNPDeviceID")?.ToString() ?? "\0", StringComparison.OrdinalIgnoreCase)));
                if (disk is not null) disk["smart_predict_failure"] = prediction.GetValueOrDefault("PredictFailure");
            }
            var smart = Query("SELECT InstanceName, VendorSpecific FROM MSStorageDriver_FailurePredictData",
                new[] { "InstanceName", "VendorSpecific" }, @"ROOT\WMI");
            foreach (var row in smart)
            {
                var instance = row.GetValueOrDefault("InstanceName")?.ToString();
                var disk = disks.FirstOrDefault(d => !string.IsNullOrWhiteSpace(instance) &&
                    instance.Contains(d.GetValueOrDefault("PNPDeviceID")?.ToString() ?? "\0", StringComparison.OrdinalIgnoreCase));
                var raw = row.GetValueOrDefault("VendorSpecific")?.ToString();
                if (disk is not null && !string.IsNullOrWhiteSpace(raw))
                {
                    try { disk["smart_temperature_c"] = MarcoHardwareHelpers.SmartTemperature(Convert.FromBase64String(raw)); }
                    catch (FormatException) { disk["smart_temperature_c"] = null; }
                }
            }
        }
        catch (Exception ex)
        {
            errors.Add(new CollectionError { Category = "storage_enrichment", Collector = "WMI", Code = ex.GetType().Name, Message = Limit(ex.Message, 900) });
        }
    }

    private static int? ToInt(object? value)
    {
        if (value is null) return null;
        return int.TryParse(value.ToString(), out var parsed) ? parsed : null;
    }

    private static ulong? ToUInt64(object? value)
    {
        if (value is null) return null;
        return ulong.TryParse(value.ToString(), out var parsed) ? parsed : null;
    }

    private static void Collect(string category, string query, string[] fields,
        IDictionary<string, List<Dictionary<string, object?>>> components,
        IDictionary<string, CollectionStatus> statuses, ICollection<CollectionError> errors, string scope = @"ROOT\CIMV2")
    {
        try
        {
            var rows = Query(query, fields, scope);
            foreach (var row in rows)
            {
                row["type"] = category;
                row["component_key"] = ComponentKey(category, row);
            }
            components[category] = rows;
            statuses[category] = Status(true, true);
        }
        catch (Exception ex)
        {
            components[category] = [];
            statuses[category] = Status(false, false);
            errors.Add(new CollectionError { Category = category, Collector = "WMI", Code = ex.GetType().Name, Message = Limit(ex.Message, 900) });
        }
    }

    private static Dictionary<string, object?>? ReadSingle(string query, ICollection<CollectionError> errors, string category)
    {
        try { return Query(query, null, @"ROOT\CIMV2").FirstOrDefault(); }
        catch (Exception ex)
        {
            errors.Add(new CollectionError { Category = category, Collector = "WMI", Code = ex.GetType().Name, Message = Limit(ex.Message, 900) });
            return null;
        }
    }

    private static List<Dictionary<string, object?>> Query(string query, string[]? fields, string scope)
    {
        using var searcher = new ManagementObjectSearcher(scope, query);
        using var results = searcher.Get();
        var output = new List<Dictionary<string, object?>>();
        foreach (ManagementObject item in results)
        {
            using (item)
            {
                var row = new Dictionary<string, object?>();
                var names = fields ?? item.Properties.Cast<PropertyData>().Select(p => p.Name).ToArray();
                foreach (var name in names)
                {
                    try
                    {
                        var value = item[name];
                        row[name] = value switch
                        {
                            null => null,
                            byte[] bytes => Convert.ToBase64String(bytes),
                            Array array => string.Join(",", array.Cast<object>().Select(x => x?.ToString())),
                            _ => value
                        };
                    }
                    catch { row[name] = null; }
                }
                output.Add(row);
            }
        }
        return output;
    }

    private static Dictionary<string, object?> ToComponent(Dictionary<string, object?> row, string type)
    {
        row["type"] = type;
        row["component_key"] = type;
        return row;
    }

    private static string ComponentKey(string category, IReadOnlyDictionary<string, object?> row)
    {
        if (category == "tpm") return "tpm";
        var candidates = category switch
        {
            "cpu" => new[] { "DeviceID", "ProcessorId" },
            "memory" => new[] { "DeviceLocator", "BankLabel", "SerialNumber" },
            "storage" => new[] { "DeviceID", "SerialNumber", "Model" },
            "network" => new[] { "GUID", "MACAddress", "PNPDeviceID" },
            "gpu" => new[] { "PNPDeviceID", "Name" },
            "monitor" => new[] { "PNPDeviceID", "SerialNumberID", "UserFriendlyName" },
            "optical" => new[] { "PNPDeviceID", "DeviceID" },
            _ => new[] { "DeviceID", "PNPDeviceID", "SerialNumber", "Name" }
        };
        foreach (var candidate in candidates)
        {
            if (row.TryGetValue(candidate, out var value) && value is not null)
            {
                var text = value.ToString()?.Trim();
                if (!string.IsNullOrWhiteSpace(text) && text != "0")
                    return text.Length > 180 ? text[..180] : text;
            }
        }
        var canonical = JsonSerializer.Serialize(row, JsonOptions);
        return "sha256-" + Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(canonical))).ToLowerInvariant()[..48];
    }

    private static CollectionStatus Status(bool success, bool complete) => new()
    {
        Status = success ? "success" : "failed",
        Complete = complete
    };

    private static string? BuildFqdn(string? dnsHost, string? domain)
    {
        if (string.IsNullOrWhiteSpace(dnsHost)) return null;
        if (dnsHost.Contains('.', StringComparison.Ordinal)) return dnsHost;
        if (string.IsNullOrWhiteSpace(domain) || domain.Equals("WORKGROUP", StringComparison.OrdinalIgnoreCase)) return null;
        return $"{dnsHost}.{domain}";
    }

    private static string? Clean(string? value)
    {
        if (string.IsNullOrWhiteSpace(value)) return null;
        var text = value.Trim();
        if (new[] { "none", "unknown", "not available", "not specified", "not applicable", "system serial number", "n/a", "default string", "to be filled by o.e.m." }.Contains(text, StringComparer.OrdinalIgnoreCase)) return null;
        if (text.All(c => c == '0' || c == '-' || c == ' ') || text.Equals("FFFFFFFF-FFFF-FFFF-FFFF-FFFFFFFFFFFF", StringComparison.OrdinalIgnoreCase)) return null;
        return text.Length > 255 ? text[..255] : text;
    }

    private static string Limit(string value, int max) => value.Length <= max ? value : value[..max];

    private sealed class InventoryReport
    {
        [JsonPropertyName("schema_version")] public string SchemaVersion { get; init; } = "1.0";
        [JsonPropertyName("report_id")] public Guid ReportId { get; init; }
        [JsonPropertyName("agent_version")] public string AgentVersion { get; init; } = "";
        [JsonPropertyName("status")] public string Status { get; init; } = "partial";
        [JsonPropertyName("started_at")] public DateTimeOffset StartedAt { get; init; }
        [JsonPropertyName("completed_at")] public DateTimeOffset CompletedAt { get; init; }
        [JsonPropertyName("hostname")] public string Hostname { get; init; } = "";
        [JsonPropertyName("fqdn")] public string? Fqdn { get; init; }
        [JsonPropertyName("domain_name")] public string? DomainName { get; init; }
        [JsonPropertyName("manufacturer")] public string? Manufacturer { get; init; }
        [JsonPropertyName("model")] public string? Model { get; init; }
        [JsonPropertyName("os_name")] public string? OsName { get; init; }
        [JsonPropertyName("os_version")] public string? OsVersion { get; init; }
        [JsonPropertyName("os_architecture")] public string? OsArchitecture { get; init; }
        [JsonPropertyName("identifiers")] public Dictionary<string, string?> Identifiers { get; init; } = [];
        [JsonPropertyName("collection_status")] public Dictionary<string, CollectionStatus> CollectionStatus { get; init; } = [];
        [JsonPropertyName("components")] public Dictionary<string, List<Dictionary<string, object?>>> Components { get; init; } = [];
        [JsonPropertyName("errors")] public List<CollectionError> Errors { get; init; } = [];
    }

    private sealed class CollectionStatus
    {
        [JsonPropertyName("status")] public string Status { get; init; } = "";
        [JsonPropertyName("complete")] public bool Complete { get; init; }
    }

    private sealed class CollectionError
    {
        [JsonPropertyName("category")] public string Category { get; init; } = "";
        [JsonPropertyName("collector")] public string Collector { get; init; } = "";
        [JsonPropertyName("code")] public string Code { get; init; } = "";
        [JsonPropertyName("message")] public string Message { get; init; } = "";
    }
}
