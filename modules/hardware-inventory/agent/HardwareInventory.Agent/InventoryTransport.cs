using Microsoft.Extensions.Configuration;
using System.Text;
using System.Text.Json;
using System.Security.Cryptography;
using System.Globalization;
using System.Net;

namespace HardwareInventory.Agent;

public sealed class InventoryTransport(HttpClient http, IConfiguration configuration, CredentialStore credentials)
{
    public async Task SendAsync(string payload, CancellationToken ct)
    {
        var options = configuration.GetSection("Inventory").Get<AgentOptions>() ?? new();
        if (!Uri.TryCreate(options.Endpoint, UriKind.Absolute, out var uri)
            || (uri.Scheme != Uri.UriSchemeHttps && !(options.AllowInsecureHttp && uri.Scheme == Uri.UriSchemeHttp)))
            throw new InvalidOperationException("Inventory.Endpoint must use HTTPS unless Inventory.AllowInsecureHttp is enabled for an isolated network.");

        using var request = new HttpRequestMessage(HttpMethod.Post, uri)
        {
            Content = new StringContent(payload, Encoding.UTF8, "application/json")
        };
        var token = credentials.ReadToken();
        var timestamp = DateTimeOffset.UtcNow.ToUnixTimeSeconds().ToString(CultureInfo.InvariantCulture);
        // The API requires a canonical UUIDv4 (8-4-4-4-12, version nibble 4 and
        // variant 8/9/a/b). "N" produced 32 bare hex characters and every request
        // was rejected with agent_credentials_missing.
        var nonce = Guid.NewGuid().ToString("D");
        var signedMessage = Encoding.UTF8.GetBytes(timestamp + "\n" + nonce + "\n" + payload);
        using var hmac = new HMACSHA256(Encoding.UTF8.GetBytes(token));
        var signature = Convert.ToHexString(hmac.ComputeHash(signedMessage)).ToLowerInvariant();

        request.Headers.Add("X-Agent-Id", options.AgentId);
        request.Headers.Add("X-Agent-Token", token);
        request.Headers.Add("X-Agent-Timestamp", timestamp);
        request.Headers.Add("X-Agent-Nonce", nonce);
        request.Headers.Add("X-Agent-Signature", signature);

        using var response = await http.SendAsync(request, HttpCompletionOption.ResponseHeadersRead, ct);
        if (!response.IsSuccessStatusCode)
        {
            var detail = await ReadLimitedAsync(response, 4096, ct);
            throw new HttpRequestException(
                $"API {(int)response.StatusCode}: {detail}",
                null,
                response.StatusCode);
        }

        await using var responseStream = await response.Content.ReadAsStreamAsync(ct);
        using var acknowledgement = await JsonDocument.ParseAsync(responseStream, cancellationToken: ct);
        var root = acknowledgement.RootElement;
        if (!root.TryGetProperty("ok", out var ok) || ok.ValueKind != JsonValueKind.True
            || !root.TryGetProperty("acknowledged", out var accepted) || accepted.ValueKind != JsonValueKind.True)
            throw new HttpRequestException("Inventory API response did not contain a valid acknowledgement; the snapshot remains queued.");
    }

    private static async Task<string> ReadLimitedAsync(HttpResponseMessage response, int maximumBytes, CancellationToken ct)
    {
        await using var stream = await response.Content.ReadAsStreamAsync(ct);
        var buffer = new byte[1024];
        using var output = new MemoryStream();
        while (output.Length < maximumBytes)
        {
            var remaining = (int)Math.Min(buffer.Length, maximumBytes - output.Length);
            var read = await stream.ReadAsync(buffer.AsMemory(0, remaining), ct);
            if (read == 0) break;
            output.Write(buffer, 0, read);
        }
        var result = Encoding.UTF8.GetString(output.ToArray());
        return output.Length >= maximumBytes ? result + " [response truncated]" : result;
    }
}
