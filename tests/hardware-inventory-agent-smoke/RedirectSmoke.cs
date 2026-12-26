using System.Net;
using System.Net.Sockets;
using System.Text;
using System.Net.Security;
using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;

internal static class RedirectSmoke
{
    public static async Task RunAsync(HttpClientHandler handler)
    {
        using var timeout = new CancellationTokenSource(TimeSpan.FromSeconds(20));
        using var origin = new TcpListener(IPAddress.Loopback, 0);
        using var destination = new TcpListener(IPAddress.Loopback, 0);
        origin.Start();
        destination.Start();
        var port = ((IPEndPoint)origin.LocalEndpoint).Port;
        var next = ((IPEndPoint)destination.LocalEndpoint).Port;
        using var key = RSA.Create(2048);
        var certRequest = new CertificateRequest("CN=localhost", key, HashAlgorithmName.SHA256, RSASignaturePadding.Pkcs1);
        using var generated = certRequest.CreateSelfSigned(DateTimeOffset.UtcNow.AddMinutes(-1), DateTimeOffset.UtcNow.AddHours(1));
        // Schannel needs a certificate whose private key can be opened from the Windows key store.
        using var cert = X509CertificateLoader.LoadPkcs12(generated.Export(X509ContentType.Pfx), (string?)null,
            X509KeyStorageFlags.UserKeySet);
        handler.ServerCertificateCustomValidationCallback = (_, remote, _, _) => remote?.Thumbprint == cert.Thumbprint;
        handler.UseProxy = false;
        var request = RespondAsync();
        using var client = new HttpClient(handler);
        using var message = new HttpRequestMessage(HttpMethod.Post, $"https://127.0.0.1:{port}/inventory");
        message.Headers.Add("X-Agent-Token", "fixture-token");
        message.Headers.Add("X-Agent-Signature", "fixture-signature");
        using var result = await client.SendAsync(message, timeout.Token);
        await request;
        if (result.StatusCode != HttpStatusCode.Found || destination.Pending())
            throw new InvalidOperationException("Agent followed a 302 to the second listener.");
        Console.WriteLine("PASS 302 left at origin; no request reached the redirect destination.");

        async Task RespondAsync()
        {
            using var peer = await origin.AcceptTcpClientAsync(timeout.Token);
            await using var stream = new SslStream(peer.GetStream());
            await stream.AuthenticateAsServerAsync(new SslServerAuthenticationOptions { ServerCertificate = cert }, timeout.Token);
            using var input = new StreamReader(stream, Encoding.ASCII, leaveOpen: true);
            bool hasToken = false, hasSignature = false;
            while (await input.ReadLineAsync(timeout.Token) is { Length: > 0 } line)
            {
                hasToken |= line.Equals("X-Agent-Token: fixture-token", StringComparison.OrdinalIgnoreCase);
                hasSignature |= line.Equals("X-Agent-Signature: fixture-signature", StringComparison.OrdinalIgnoreCase);
            }
            if (!hasToken || !hasSignature) throw new InvalidOperationException("Mock origin did not receive both fixture headers.");
            await stream.WriteAsync(Encoding.ASCII.GetBytes($"HTTP/1.1 302 Found\r\nLocation: https://127.0.0.1:{next}/target\r\nContent-Length: 0\r\nConnection: close\r\n\r\n"), timeout.Token);
        }
    }
}
