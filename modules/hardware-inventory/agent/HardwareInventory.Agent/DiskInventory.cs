// Disk selection / serial normalisation for the Hardware Inventory Agent.
//
// Derived from GLPI Agent, file lib/GLPI/Agent/Task/Inventory/Win32/Storages.pm
// (sub _getDrives and sub _decodeSerialNumber), commit 012b1ff.
//   Source:  https://github.com/glpi-project/glpi-agent
//   License: GNU General Public License, version 2 (see the project's LICENSE file).
//   Ported from Perl to C# for this project; behaviour kept intentionally close:
//     * MSFT_PhysicalDisk (root\Microsoft\Windows\Storage) is preferred over Win32_DiskDrive;
//     * serial = AdapterSerialNumber, else SerialNumber, first whitespace-delimited token;
//     * hex-encoded, space padded serials are decoded only for VirtualBox disks;
//     * MediaType 3/4/5 => HDD/SSD/SCM, BusType code => interface name.
// See THIRD-PARTY-NOTICES.md.
using System.Text;
using System.Text.RegularExpressions;
namespace HardwareInventory.Agent;
public static class DiskInventory {
 private static readonly Dictionary<int,string> BusTypes=new() {
  [0]="UNKNOWN",[1]="SCSI",[2]="ATAPI",[3]="ATA",[4]="1394",[5]="SSA",[6]="Fibre Channel",[7]="USB",[8]="RAID",
  [9]="iSCSI",[10]="SAS",[11]="SATA",[12]="SD",[13]="MMC",[15]="File-Backed Virtual",[16]="Storage Spaces",[17]="NVMe" };
 private static readonly Dictionary<string,string> MediaTypes=new() { ["3"]="HDD",["4"]="SSD",["5"]="SCM" };
 public static List<Dictionary<string,object?>> Build(List<Dictionary<string,object?>> storage,List<Dictionary<string,object?>> legacy) {
  var source=storage.Count>0?storage:legacy;
  var rows=new List<Dictionary<string,object?>>();
  foreach(var d in source) {
   var model=Text(d,"Model"); if(model.Length==0)model=Text(d,"Caption"); if(model.Length==0)model=Text(d,"FriendlyName");
   var serial=Text(d,"AdapterSerialNumber"); if(serial.Length==0)serial=Text(d,"SerialNumber");
   serial=FirstToken(serial);
   if(serial.Length>0&&model.Contains("VBOX HARDDISK ATA",StringComparison.Ordinal))serial=DecodeSerial(serial);
   var iface=Text(d,"InterfaceType");
   if(iface.Length==0&&int.TryParse(Text(d,"BusType"),out var bus))iface=BusTypes.TryGetValue(bus,out var bn)?bn:BusTypes[0];
   var media=Text(d,"MediaType"); if(MediaTypes.TryGetValue(media,out var mt))media=mt;
   var firmware=Text(d,"FirmwareVersion"); if(firmware.Length==0)firmware=Text(d,"FirmwareRevision");
   var index=Text(d,"DeviceId"); if(index.Length==0)index=Text(d,"Index");
   rows.Add(new Dictionary<string,object?>(StringComparer.OrdinalIgnoreCase) {
    ["Index"]=index,["Model"]=model,["SerialNumber"]=serial,["InterfaceType"]=iface,["MediaType"]=media,
    ["Size"]=d.TryGetValue("Size",out var size)?size:null,["FirmwareRevision"]=firmware.Trim(),
    ["Source"]=storage.Count>0?"MSFT_PhysicalDisk":"Win32_DiskDrive" });
  }
  return rows.OrderBy(r=>int.TryParse(r["Index"]?.ToString(),out var i)?i:int.MaxValue).ToList();
 }
 public static string FirstToken(string value){var m=Regex.Match(value.Trim(),@"^\S+");return m.Success?m.Value:"";}
 // GLPI _decodeSerialNumber: hex words of 2 chars, characters of each pair swapped, trailing spaces stripped.
 public static string DecodeSerial(string serial) {
  if(!Regex.IsMatch(serial,"^[0-9a-f]+$")||serial.Length%4!=0)return serial;
  var chars=new List<char>();
  for(var i=0;i<serial.Length;i+=2)chars.Add((char)Convert.ToInt32(serial.Substring(i,2),16));
  var sb=new StringBuilder();
  for(var i=0;i+1<chars.Count;i+=2){sb.Append(chars[i+1]);sb.Append(chars[i]);}
  return sb.ToString().TrimEnd(' ');
 }
 private static string Text(Dictionary<string,object?> d,string key)=>d.TryGetValue(key,out var v)&&v is not null?(v.ToString()??"").Trim():"";
}
