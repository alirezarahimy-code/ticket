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

// Use a real test root CA and a separate localhost server certificate. Importing a
// CA:false self-signed leaf into Windows Root is not consistently trusted by Schannel.
using var rootRsa = RSA.Create(2048);
var rootRequest = new CertificateRequest("CN=Ticket Hardware Inventory Test Root", rootRsa, HashAlgorithmName.SHA256, RSASignaturePadding.Pkcs1);
rootRequest.CertificateExtensions.Add(new X509BasicConstraintsExtension(true, false, 0, true));
rootRequest.CertificateExtensions.Add(new X509KeyUsageExtension(X509KeyUsageFlags.KeyCertSign | X509KeyUsageFlags.CrlSign, true));
rootRequest.CertificateExtensions.Add(new X509SubjectKeyIdentifierExtension(rootRequest.PublicKey, false));
using var rootCertificate = rootRequest.CreateSelfSigned(DateTimeOffset.UtcNow.AddMinutes(-5), DateTimeOffset.UtcNow.AddDays(2));

using var serverRsa = RSA.Create(2048);
var request = new CertificateRequest("CN=localhost", serverRsa, HashAlgorithmName.SHA256, RSASignaturePadding.Pkcs1);
request.CertificateExtensions.Add(new X509BasicConstraintsExtension(false, false, 0, true));
request.CertificateExtensions.Add(new X509KeyUsageExtension(X509KeyUsageFlags.DigitalSignature | X509KeyUsageFlags.KeyEncipherment, false));
var subjectAlternativeNames = new SubjectAlternativeNameBuilder();
subjectAlternativeNames.AddDnsName("localhost");
subjectAlternativeNames.AddIpAddress(IPAddress.Loopback);
request.CertificateExtensions.Add(subjectAlternativeNames.Build());
var enhancedKeyUsages = new OidCollection();
enhancedKeyUsages.Add(new Oid("1.3.6.1.5.5.7.3.1"));
request.CertificateExtensions.Add(new X509EnhancedKeyUsageExtension(enhancedKeyUsages, false));
using var issuedCertificate = request.Create(rootCertificate, DateTimeOffset.UtcNow.AddMinutes(-5), DateTimeOffset.UtcNow.AddDays(2), RandomNumberGenerator.GetBytes(16));
using var certificate = issuedCertificate.CopyWithPrivateKey(serverRsa);
if (!certificate.HasPrivateKey) throw new InvalidOperationException("The mock TLS server certificate does not contain its private key.");
File.WriteAllBytes(publicCertificatePath, rootCertificate.Export(X509ContentType.Cert));

var builder = WebApplication.CreateBuilder(args);
builder.WebHost.ConfigureKestrel(options => options.Listen(IPAddress.Loopback, port, listen => { listen.UseHttps(certificate, https => https.SslProtocols = SslProtocols.Tls12); listen.Protocols = HttpProtocols.Http1; }));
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
