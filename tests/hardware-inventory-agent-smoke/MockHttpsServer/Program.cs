using System.Security.Authentication;
using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;
using Microsoft.AspNetCore.Server.Kestrel.Core;
using System.Text;

var certificatePath = Environment.GetEnvironmentVariable("HWI_MOCK_CERT") ?? throw new InvalidOperationException("HWI_MOCK_CERT is required.");
var certificatePassword = Environment.GetEnvironmentVariable("HWI_MOCK_CERT_PASSWORD") ?? "";
var expectedToken = Environment.GetEnvironmentVariable("HWI_MOCK_TOKEN") ?? throw new InvalidOperationException("HWI_MOCK_TOKEN is required.");
var logPath = Environment.GetEnvironmentVariable("HWI_MOCK_LOG") ?? throw new InvalidOperationException("HWI_MOCK_LOG is required.");
var port = int.Parse(Environment.GetEnvironmentVariable("HWI_MOCK_PORT") ?? "44391");
using var certificate = X509CertificateLoader.LoadPkcs12FromFile(certificatePath, certificatePassword, X509KeyStorageFlags.EphemeralKeySet);
if (!certificate.HasPrivateKey) throw new InvalidOperationException("The mock TLS certificate does not contain its private key.");
if (!certificate.Extensions.OfType<X509EnhancedKeyUsageExtension>().Any(eku => eku.EnhancedKeyUsages.Cast<Oid>().Any(oid => oid.Value == "1.3.6.1.5.5.7.3.1")))
    throw new InvalidOperationException("The mock TLS certificate is missing the Server Authentication EKU.");

var builder = WebApplication.CreateBuilder(args);
builder.WebHost.ConfigureKestrel(options => options.ListenLocalhost(port, listen => { listen.UseHttps(certificate, https => https.SslProtocols = SslProtocols.Tls12); listen.Protocols = HttpProtocols.Http1; }));
var app = builder.Build();

app.MapGet("/health", () => Results.Ok(new { ok = true }));
app.MapPost("/api/hardware-inventory.php", async (HttpContext context) =>
{
    await context.Request.Body.CopyToAsync(Stream.Null, context.RequestAborted);
    var supplied = context.Request.Headers["X-Agent-Token"].ToString();
    var expectedBytes = Encoding.UTF8.GetBytes(expectedToken);
    var suppliedBytes = Encoding.UTF8.GetBytes(supplied);
    var accepted = expectedBytes.Length == suppliedBytes.Length
        && CryptographicOperations.FixedTimeEquals(expectedBytes, suppliedBytes);
    File.AppendAllText(logPath, $"{DateTimeOffset.UtcNow:O} {(accepted ? "accepted" : "rejected")}\n");
    if (!accepted)
    {
        context.Response.StatusCode = StatusCodes.Status401Unauthorized;
        await context.Response.WriteAsJsonAsync(new { ok = false, error = "invalid_token" });
        return;
    }
    await context.Response.WriteAsJsonAsync(new { ok = true, acknowledged = true });
});
await app.RunAsync();
