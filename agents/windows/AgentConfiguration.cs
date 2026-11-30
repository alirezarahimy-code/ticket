using System.Security.Cryptography;
using System.Text;

namespace Ticket.HardwareInventory.Agent;

internal static class AgentConfiguration
{
    private static string ProtectedTokenPath => Path.Combine(
        Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData),
        "Ticket", "HardwareInventory", "agent-token.dpapi");

    public static string? ReadToken()
    {
        var environmentToken = Environment.GetEnvironmentVariable("TICKET_INVENTORY_TOKEN")?.Trim();
        if (!string.IsNullOrWhiteSpace(environmentToken)) return environmentToken;
        if (!File.Exists(ProtectedTokenPath)) return null;
        try
        {
            var encrypted = File.ReadAllBytes(ProtectedTokenPath);
            var clear = ProtectedData.Unprotect(encrypted, optionalEntropy: null, DataProtectionScope.LocalMachine);
            var token = Encoding.UTF8.GetString(clear).Trim();
            CryptographicOperations.ZeroMemory(clear);
            return token;
        }
        catch (Exception ex) when (ex is CryptographicException or IOException or UnauthorizedAccessException)
        {
            Console.Error.WriteLine($"Unable to read the protected agent token: {ex.Message}");
            return null;
        }
    }
}
