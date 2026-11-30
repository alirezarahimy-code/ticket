using System.ComponentModel;
using System.Runtime.InteropServices;
using System.Security.Cryptography;

namespace Ticket.HardwareInventory.Agent;

internal static class WindowsDpapi
{
    private const uint CryptProtectLocalMachine = 0x00000004;

    [StructLayout(LayoutKind.Sequential)]
    private struct DataBlob
    {
        public int Size;
        public IntPtr Data;
    }

    [DllImport("crypt32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool CryptProtectData(ref DataBlob input, string? description, IntPtr optionalEntropy, IntPtr reserved, IntPtr prompt, uint flags, out DataBlob output);

    [DllImport("crypt32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool CryptUnprotectData(ref DataBlob input, IntPtr description, IntPtr optionalEntropy, IntPtr reserved, IntPtr prompt, uint flags, out DataBlob output);

    [DllImport("kernel32.dll", SetLastError = true)]
    private static extern IntPtr LocalFree(IntPtr memory);

    public static bool SelfTest()
    {
        var clear = RandomNumberGenerator.GetBytes(32);
        byte[]? encrypted = null;
        byte[]? restored = null;
        try
        {
            encrypted = ProtectForLocalMachine(clear);
            restored = UnprotectForLocalMachine(encrypted);
            return CryptographicOperations.FixedTimeEquals(clear, restored);
        }
        finally
        {
            CryptographicOperations.ZeroMemory(clear);
            if (encrypted is not null) CryptographicOperations.ZeroMemory(encrypted);
            if (restored is not null) CryptographicOperations.ZeroMemory(restored);
        }
    }

    public static byte[] ProtectForLocalMachine(byte[] clear)
    {
        if (!OperatingSystem.IsWindows()) throw new PlatformNotSupportedException("Windows DPAPI is available only on Windows.");
        return Transform(clear, protect: true);
    }

    public static byte[] UnprotectForLocalMachine(byte[] encrypted)
    {
        if (!OperatingSystem.IsWindows()) throw new PlatformNotSupportedException("Windows DPAPI is available only on Windows.");
        return Transform(encrypted, protect: false);
    }

    private static byte[] Transform(byte[] inputBytes, bool protect)
    {
        if (inputBytes.Length == 0) throw new ArgumentException("DPAPI input cannot be empty.", nameof(inputBytes));
        var handle = GCHandle.Alloc(inputBytes, GCHandleType.Pinned);
        var input = new DataBlob { Size = inputBytes.Length, Data = handle.AddrOfPinnedObject() };
        DataBlob output;
        try
        {
            var success = protect
                ? CryptProtectData(ref input, null, IntPtr.Zero, IntPtr.Zero, IntPtr.Zero, CryptProtectLocalMachine, out output)
                : CryptUnprotectData(ref input, IntPtr.Zero, IntPtr.Zero, IntPtr.Zero, IntPtr.Zero, 0, out output);
            if (!success) throw new Win32Exception(Marshal.GetLastWin32Error(), "Windows DPAPI operation failed.");
        }
        finally
        {
            handle.Free();
        }

        try
        {
            var result = new byte[output.Size];
            Marshal.Copy(output.Data, result, 0, output.Size);
            return result;
        }
        finally
        {
            if (output.Data != IntPtr.Zero)
            {
                if (!protect && output.Size > 0)
                {
                    for (var index = 0; index < output.Size; index++)
                        Marshal.WriteByte(output.Data, index, 0);
                }
                LocalFree(output.Data);
            }
        }
    }
}
