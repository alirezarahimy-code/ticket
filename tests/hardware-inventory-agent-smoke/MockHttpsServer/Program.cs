using System.Security.Authentication;
using System.Net;
using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;
using Microsoft.AspNetCore.Server.Kestrel.Core;
using System.Text;

var expectedToken = Environment.GetEnvironmentVariable("HWI_MOCK_TOKEN") ?? throw new InvalidOperationException("HWI_MOCK_TOKEN is required.");
var logPath = Environment.GetEnvironmentVariable("HWI_MOCK_LOG") ?? throw new InvalidOperationException("HWI_MOCK_LOG is required.");
var publicCertificatePath = Environment.GetEnvironmentVariable("HWI_MOCK_CERT_PUBLIC") ?? throw new InvalidOperationException("HWI_MOCK_CERT_PUBLIC is required.");
var port = int.Parse(Environment.GetEnvironmentVariable("HWI_MOCK_PORT") ?? "44391");

var pfxPath = Environment.GetEnvironmentVariable("HWI_MOCK_CERT_PFX") ?? throw new InvalidOperationException("HWI_MOCK_CERT_PFX is required.");
var pfxPassword = Environment.GetEnvironmentVariable("HWI_MOCK_CERT_PASSWORD") ?? throw new InvalidOperationException("HWI_MOCK_CERT_PASSWORD is required.");
using var certificate = X509CertificateLoader.LoadPkcs12FromFile(
    pfxPath,
    pfxPassword,
    X509KeyStorageFlags.MachineKeySet | X509KeyStorageFlags.PersistKeySet);
if (!certificate.HasPrivateKey || certificate.GetNameInfo(X509NameType.DnsName, false) != "localhost")
    throw new InvalidOperationException("The mock TLS PFX must contain a private-key server certificate for localhost.");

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
