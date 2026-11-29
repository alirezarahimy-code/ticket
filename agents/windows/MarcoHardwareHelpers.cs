// Adapted from Marco Inventory collectors (MIT).
// Original: https://github.com/djlactose/Marco
// Copyright (c) 2026 djlactose. See THIRD-PARTY-NOTICES.md.
namespace Ticket.HardwareInventory.Agent;

internal static class MarcoHardwareHelpers
{
    private const ulong MaxCapacityPlaceholderKb = 0x8000_0000;

    // Adapted from Marco.Inventory/Collectors/MemoryCollector.cs
    public static long? SanitizeMaxMemory(ulong maxKb, long installedBytes)
    {
        if (maxKb == 0 || maxKb > long.MaxValue / 1024) return null;
        var bytes = (long)maxKb * 1024;
        return bytes < installedBytes ? null : bytes;
    }

    public static string? DescribeMemoryType(int? code) => code switch
    {
        20 => "DDR", 21 => "DDR2", 22 => "DDR2 FB-DIMM", 24 => "DDR3",
        26 => "DDR4", 27 => "LPDDR", 28 => "LPDDR2", 29 => "LPDDR3",
        30 => "LPDDR4", 34 => "DDR5", 35 => "LPDDR5", _ => null,
    };

    public static string? DescribeFormFactor(int? code) => code switch
    {
        8 => "DIMM",
        12 => "SODIMM",
        _ => null,
    };

    // Adapted from Marco.Inventory/Collectors/StorageCollector.cs
    public static string? DescribeMediaType(int? mediaType) => mediaType switch
    {
        3 => "HDD", 4 => "SSD", 5 => "SCM", _ => null,
    };

    public static string? DescribeBusType(int? busType) => busType switch
    {
        1 => "SCSI", 2 => "ATAPI", 3 => "ATA", 4 => "1394", 5 => "SSA",
        6 => "Fibre Channel", 7 => "USB", 8 => "RAID", 9 => "iSCSI",
        10 => "SAS", 11 => "SATA", 12 => "SD", 13 => "MMC", 14 => "Virtual",
        15 => "File-backed virtual", 16 => "Storage Spaces", 17 => "NVMe",
        18 => "SCM", _ => null,
    };

    public static string? DescribeHealth(int? health) => health switch
    {
        0 => "Healthy", 1 => "Warning", 2 => "Unhealthy", 5 => "Unknown", _ => null,
    };

    public static string? PartitionStyle(string? type)
    {
        if (string.IsNullOrWhiteSpace(type)) return null;
        return type.StartsWith("GPT", StringComparison.OrdinalIgnoreCase) || Guid.TryParse(type, out _) ? "GPT" : "MBR";
    }

    /// <summary>
    /// SMART ATA attribute 194 (fallback 190) parser adapted from Marco.
    /// The first raw byte is interpreted as the temperature only for these attribute IDs.
    /// </summary>
    public static int? SmartTemperature(byte[]? vendorSpecific)
    {
        if (vendorSpecific is null || vendorSpecific.Length < 14) return null;
        int? airflow = null;
        for (int off = 2; off + 12 <= vendorSpecific.Length; off += 12)
        {
            int id = vendorSpecific[off];
            if (id == 0) continue;
            int raw = vendorSpecific[off + 5];
            if (id == 194 && raw is > 0 and < 150) return raw;
            if (id == 190 && raw is > 0 and < 150) airflow = raw;
        }
        return airflow;
    }

    public static ulong MaxCapacityPlaceholder => MaxCapacityPlaceholderKb;
}
