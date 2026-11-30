using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;
using System.Security.Authentication;
using System.Text;

var certificatePath = Environment.GetEnvironmentVariable("HWI_MOCK_CERT") ?? throw new InvalidOperationException("HWI_MOCK_CERT is required.");
var certificatePassword = Environment.GetEnvironmentVariable("HWI_MOCK_CERT_PASSWORD") ?? "";
var expectedToken = Environment.GetEnvironmentVariable("HWI_MOCK_TOKEN") ?? throw new InvalidOperationException("HWI_MOCK_TOKEN is required.");
var logPath = Environment.GetEnvironmentVariable("HWI_MOCK_LOG") ?? throw new InvalidOperationException("HWI_MOCK_LOG is required.");
var port = int.Parse(Environment.GetEnvironmentVariable("HWI_MOCK_PORT") ?? "44391");
using var certificate = X509CertificateLoader.LoadPkcs12FromFile(certificatePath, certificatePassword, X509KeyStorageFlags.MachineKeySet | X509KeyStorageFlags.PersistKeySet);

if (!certificate.HasPrivateKey) throw new InvalidOperationException("Mock HTTPS certificate PFX does not contain a private key.");
var builder = WebApplication.CreateBuilder(args);
builder.Logging.AddConsole();
builder.Logging.SetMinimumLevel(LogLevel.Debug);
var tls12Only = Environment.GetEnvironmentVariable("HWI_MOCK_TLS12_ONLY") == "1";
builder.WebHost.ConfigureKestrel(options => options.ListenLocalhost(port, listen => listen.UseHttps(certificate, https =>
{
    if (tls12Only) https.SslProtocols = SslProtocols.Tls12;
})));
var app = builder.Build();

app.MapGet("/health", () => Results.Ok(new { ok = true }));
app.MapPost("/api/hardware-inventory.php", async (HttpContext context) =>
{
    using var reader = new StreamReader(context.Request.Body, Encoding.UTF8);
    var body = await reader.ReadToEndAsync(context.RequestAborted);
    var supplied = context.Request.Headers["X-Agent-Token"].ToString();
    var expectedBytes = Encoding.UTF8.GetBytes(expectedToken);
    var suppliedBytes = Encoding.UTF8.GetBytes(supplied);
    var accepted = expectedBytes.Length == suppliedBytes.Length
        && CryptographicOperations.FixedTimeEquals(expectedBytes, suppliedBytes);
    var rollbackMarker = body.Contains("hwi-rollback-queue-preservation", StringComparison.Ordinal) ? " hwi-rollback-queue-preservation" : "";
    File.AppendAllText(logPath, $"{DateTimeOffset.UtcNow:O} {(accepted ? "accepted" : "rejected")}{(accepted ? rollbackMarker : "")}\n");
    if (!accepted)
    {
        context.Response.StatusCode = StatusCodes.Status401Unauthorized;
        await context.Response.WriteAsJsonAsync(new { ok = false, error = "invalid_token" });
        return;
    }
    await context.Response.WriteAsJsonAsync(new { ok = true, acknowledged = true });
});
await app.RunAsync();
