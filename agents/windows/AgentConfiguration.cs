using System.Security.Cryptography;
using System.Text;

namespace Ticket.HardwareInventory.Agent;

internal static class AgentConfiguration
{
    private static string ProtectedTokenPath => Path.Combine(
        Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData),
        "Ticket", "HardwareInventory", "agent-token.dpapi");

    public static int ProtectTokenFromEnvironment()
    {
        var token = Environment.GetEnvironmentVariable("TICKET_INVENTORY_TOKEN")?.Trim();
        if (string.IsNullOrWhiteSpace(token) || token.Length != 64 || !token.All(Uri.IsHexDigit))
        {
            Console.Error.WriteLine("Set TICKET_INVENTORY_TOKEN to a 64-character hexadecimal value before protecting it.");
            return 2;
        }

        try
        {
            var directory = Path.GetDirectoryName(ProtectedTokenPath)!;
            Directory.CreateDirectory(directory);
            var clear = Encoding.UTF8.GetBytes(token);
            try
            {
                var encrypted = ProtectedData.Protect(clear, optionalEntropy: null, DataProtectionScope.LocalMachine);
                var temporaryPath = ProtectedTokenPath + ".tmp";
                File.WriteAllBytes(temporaryPath, encrypted);
                File.Move(temporaryPath, ProtectedTokenPath, overwrite: true);
            }
            finally
            {
                CryptographicOperations.ZeroMemory(clear);
            }
            Console.WriteLine("Agent token protected with Windows DPAPI (LocalMachine).");
            return 0;
        }
        catch (Exception ex) when (ex is CryptographicException or IOException or UnauthorizedAccessException)
        {
            Console.Error.WriteLine($"Unable to protect agent token: {ex.Message}");
            return 1;
        }
    }

    public static string? ReadToken()
    {
        var preferProtected = string.Equals(
            Environment.GetEnvironmentVariable("TICKET_INVENTORY_PREFER_PROTECTED_TOKEN"),
            "true",
            StringComparison.OrdinalIgnoreCase);
        if (preferProtected)
            return ReadProtectedToken();

        var environmentToken = Environment.GetEnvironmentVariable("TICKET_INVENTORY_TOKEN")?.Trim();
        if (!string.IsNullOrWhiteSpace(environmentToken)) return environmentToken;
        return ReadProtectedToken();
    }

    private static string? ReadProtectedToken()
    {
        if (!File.Exists(ProtectedTokenPath)) return null;
        try
        {
            var encrypted = File.ReadAllBytes(ProtectedTokenPath);
            var clear = ProtectedData.Unprotect(encrypted, optionalEntropy: null, DataProtectionScope.LocalMachine);
            try { return Encoding.UTF8.GetString(clear).Trim(); }
            finally { CryptographicOperations.ZeroMemory(clear); }
        }
        catch (Exception ex) when (ex is CryptographicException or IOException or UnauthorizedAccessException)
        {
            Console.Error.WriteLine($"Unable to read the protected agent token: {ex.Message}");
            return null;
        }
    }
}
