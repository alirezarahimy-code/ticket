using System.Globalization;
using System.Management;
using System.Net;
using System.Net.NetworkInformation;
using System.Net.Sockets;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.RegularExpressions;
namespace HardwareInventory.Agent;
public sealed class InventoryCollector(DirectoryCollector directory) {
 public Task<(string Json,string CapturedAt)> CollectAsync(CancellationToken ct) {
  ct.ThrowIfCancellationRequested();
  var collectionStatus=new Dictionary<string,object?>(StringComparer.OrdinalIgnoreCase);
  ct.ThrowIfCancellationRequested();
  var computer=First("SELECT Name,Domain,Manufacturer,Model,UserName,PartOfDomain,DNSHostName FROM Win32_ComputerSystem",collectionStatus,"root/cimv2|Win32_ComputerSystem");
  ct.ThrowIfCancellationRequested();
  var enclosure=First("SELECT Manufacturer,Model,ChassisTypes,SerialNumber,SMBIOSAssetTag FROM Win32_SystemEnclosure",collectionStatus,"root/cimv2|Win32_SystemEnclosure");
  ct.ThrowIfCancellationRequested();
  var bios=First("SELECT Manufacturer,SMBIOSBIOSVersion,SerialNumber,ReleaseDate FROM Win32_BIOS",collectionStatus,"root/cimv2|Win32_BIOS");
  NormalizeWmiDates(bios,"ReleaseDate");
  ct.ThrowIfCancellationRequested();
  var os=First("SELECT Caption,Version,BuildNumber,OSArchitecture,InstallDate,SerialNumber,LastBootUpTime,WindowsDirectory FROM Win32_OperatingSystem",collectionStatus,"root/cimv2|Win32_OperatingSystem");
  NormalizeWmiDates(os,"InstallDate","LastBootUpTime");
  ct.ThrowIfCancellationRequested();
  var userProfiles=Query("SELECT SID,LocalPath,Loaded,Special FROM Win32_UserProfile",collectionStatus,"root/cimv2|Win32_UserProfile");
  var userProfileCount=CountRealUserProfiles(userProfiles);
  ct.ThrowIfCancellationRequested();
  var audio=Query("SELECT Name,Manufacturer,ProductName,Status FROM Win32_SoundDevice",collectionStatus,"root/cimv2|Win32_SoundDevice");
  ct.ThrowIfCancellationRequested();
  var antivirus=QuerySecurityCenter("SELECT displayName,productState,pathToSignedProductExe FROM AntiVirusProduct",collectionStatus,"root/SecurityCenter2|AntiVirusProduct");
  if(antivirus.Count==0) antivirus=InventoryEnrichment.DefenderFallback(collectionStatus);
  ct.ThrowIfCancellationRequested();
  var cpu=Query("SELECT Name,Manufacturer,NumberOfCores,NumberOfLogicalProcessors,MaxClockSpeed,ProcessorId FROM Win32_Processor",collectionStatus,"root/cimv2|Win32_Processor");
  ct.ThrowIfCancellationRequested();
  var boards=Query("SELECT Manufacturer,Product,SerialNumber,Version FROM Win32_BaseBoard",collectionStatus,"root/cimv2|Win32_BaseBoard");
  ct.ThrowIfCancellationRequested();
  var memory=Query("SELECT Capacity,Manufacturer,PartNumber,SerialNumber,Speed,SMBIOSMemoryType,DeviceLocator,BankLabel FROM Win32_PhysicalMemory",collectionStatus,"root/cimv2|Win32_PhysicalMemory");
  ct.ThrowIfCancellationRequested();
  var storageDisks=QueryIn(@"\\.\root\Microsoft\Windows\Storage","SELECT DeviceId,FriendlyName,Model,SerialNumber,AdapterSerialNumber,MediaType,BusType,Size,FirmwareVersion FROM MSFT_PhysicalDisk",collectionStatus,"root/microsoft/windows/storage|MSFT_PhysicalDisk");
  var legacyDisks=Query("SELECT Index,Model,Caption,SerialNumber,InterfaceType,MediaType,Size,FirmwareRevision FROM Win32_DiskDrive",collectionStatus,"root/cimv2|Win32_DiskDrive");
  var disks=DiskInventory.Build(storageDisks,legacyDisks);
  ct.ThrowIfCancellationRequested();
  var network=Query("SELECT Description,MACAddress,IPAddress,IPSubnet,DefaultIPGateway,DHCPEnabled FROM Win32_NetworkAdapterConfiguration WHERE IPEnabled=True",collectionStatus,"root/cimv2|Win32_NetworkAdapterConfiguration");
  ct.ThrowIfCancellationRequested();
  var gpu=Query("SELECT Name,AdapterRAM,DriverVersion,VideoProcessor FROM Win32_VideoController",collectionStatus,"root/cimv2|Win32_VideoController");
  InventoryEnrichment.ApplyGpuMemory(gpu);
  ct.ThrowIfCancellationRequested();
  var monitors=QueryWmi("SELECT InstanceName,ManufacturerName,ProductCodeID,SerialNumberID,UserFriendlyName FROM WmiMonitorID",collectionStatus,"root/wmi|WmiMonitorID");
  ct.ThrowIfCancellationRequested();
  var displayMonitors=Query("SELECT Name,MonitorManufacturer,MonitorType,PNPDeviceID FROM Win32_DesktopMonitor",collectionStatus,"root/cimv2|Win32_DesktopMonitor");
  ct.ThrowIfCancellationRequested();
  var logicalDisks=Query("SELECT DeviceID,VolumeName,FileSystem,Size,FreeSpace,DriveType FROM Win32_LogicalDisk WHERE DriveType=3",collectionStatus,"root/cimv2|Win32_LogicalDisk");
  ct.ThrowIfCancellationRequested();
  var printers=Query("SELECT Name,DriverName,PortName,Default,Network FROM Win32_Printer",collectionStatus,"root/cimv2|Win32_Printer");
  ct.ThrowIfCancellationRequested();
  var pnpDevices=Query("SELECT Name,Manufacturer,PNPClass,PNPDeviceID,Status FROM Win32_PnPEntity WHERE ConfigManagerErrorCode=0",collectionStatus,"root/cimv2|Win32_PnPEntity");
  var switchInfo=ReadSwitchInfo(collectionStatus);
  var machineGuid=ReadMachineGuid(); var captured=DateTimeOffset.UtcNow;
  ct.ThrowIfCancellationRequested();
  var directoryInfo=directory.Collect(computer);
  var host=(Get(computer,"DNSHostName")??Get(computer,"Name"))?.ToString()?.Trim().TrimEnd('.')??"";
  var domainName=Get(computer,"Domain")?.ToString()?.Trim().Trim('.')??"";
  var partOfDomain=bool.TryParse(Get(computer,"PartOfDomain")?.ToString(),out var joinedToDomain)&&joinedToDomain;
  // AD computer objects are keyed by dNSHostName (FQDN). Keep the Agent's
  // identity in that same canonical form so future selected deployments rotate
  // the existing Agent token instead of creating a duplicate short-name row.
  if(partOfDomain&&host.Length>0&&!host.Contains('.')&&domainName.Length>0) host=host+"."+domainName;
  ct.ThrowIfCancellationRequested();
  var installedSoftware=ReadInstalledSoftware();
  var payload=new {
   schema_version=1,captured_at=captured,
   computer=new {hostname=host,domain=Get(computer,"Domain"),manufacturer=Get(computer,"Manufacturer"),model=Get(computer,"Model"),computer_type=ComputerType(enclosure),case_model=Get(enclosure,"Model"),case_manufacturer=Get(enclosure,"Manufacturer"),enclosure_serial=Get(enclosure,"SerialNumber"),current_user=Get(computer,"UserName"),part_of_domain=Get(computer,"PartOfDomain"),machine_guid=machineGuid,machine_id=StableId(machineGuid,Get(bios,"SerialNumber"),Get(computer,"Name"))},
   operating_system=os,bios,directory=directoryInfo,processors=cpu,motherboards=boards,memory_modules=memory,physical_disks=disks,logical_disks=logicalDisks,network_adapters=network,graphics_adapters=gpu,monitors,display_monitors=displayMonitors,printers,pnp_devices=pnpDevices,audio_devices=audio,antivirus_products=antivirus,user_profile_count=userProfileCount,
   network_interfaces=NetworkInterface.GetAllNetworkInterfaces().Select(n=>new {n.Name,description=n.Description,type=n.NetworkInterfaceType.ToString(),status=n.OperationalStatus.ToString(),mac=n.GetPhysicalAddress().ToString()}).ToArray(),
   installed_software=installedSoftware,@switch=switchInfo,collection_status=collectionStatus
  };
  return Task.FromResult((JsonSerializer.Serialize(payload),captured.ToString("O")));
 }
 private static int CountRealUserProfiles(List<Dictionary<string,object?>> profiles) {
  var seen=new HashSet<string>(StringComparer.OrdinalIgnoreCase);
  foreach(var profile in profiles) {
   var special=bool.TryParse(Get(profile,"Special")?.ToString(),out var isSpecial)&&isSpecial;
   if(special) continue;
   var path=Get(profile,"LocalPath")?.ToString()?.Trim()??"";
   var name=Path.GetFileName(path.TrimEnd(Path.DirectorySeparatorChar,Path.AltDirectorySeparatorChar));
   if(string.IsNullOrWhiteSpace(name)) name=Get(profile,"Name")?.ToString()?.Trim()??"";
   if(string.IsNullOrWhiteSpace(name)||name.EndsWith("$",StringComparison.Ordinal)
      ||new[]{"public","default","default user","all users","defaultuser0","systemprofile","localservice","networkservice"}.Contains(name,StringComparer.OrdinalIgnoreCase)) continue;
   var sid=Get(profile,"SID")?.ToString()?.Trim()??"";
   seen.Add(string.IsNullOrWhiteSpace(sid)?name:sid);
  }
  return seen.Count;
 }
 private static Dictionary<string,object?> First(string q,IDictionary<string,object?> status,string key)=>Query(q,status,key).FirstOrDefault()??new();
 private static System.Management.EnumerationOptions QueryOptions()=>new System.Management.EnumerationOptions(){Timeout=TimeSpan.FromSeconds(20),ReturnImmediately=true,Rewindable=false};
 private static string ComputerType(Dictionary<string,object?> enclosure) {
  if(enclosure.TryGetValue("ChassisTypes",out var raw)&&raw is Array values) {
   var codes=values.Cast<object?>().Select(v=>int.TryParse(v?.ToString(),out var n)?n:0).ToArray();
   if(codes.Any(n=>new[]{8,9,10,11,12,14,18,21,30,31,32}.Contains(n))) return "لپ‌تاپ / قابل‌حمل";
   if(codes.Any(n=>n==3||n==4||n==5||n==6||n==7||n==15||n==16)) return "رایانه رومیزی";
  }
  return "نامشخص";
 }
 private static List<Dictionary<string,object?>> QuerySecurityCenter(string q,IDictionary<string,object?> status,string key) {
  var rows=new List<Dictionary<string,object?>>();
  var attemptedAt=DateTimeOffset.UtcNow.ToString("O");
  try {
   var scope=new ManagementScope(@"\\.\root\SecurityCenter2"); scope.Connect();
   using var search=new ManagementObjectSearcher(scope,new ObjectQuery(q),QueryOptions()); using var result=search.Get();
   foreach(ManagementObject item in result) using(item) {
    var row=new Dictionary<string,object?>(StringComparer.OrdinalIgnoreCase);
    foreach(PropertyData p in item.Properties) row[p.Name]=p.Value?.ToString();
    rows.Add(row);
   }
  } catch(Exception ex) {
   status[key]=new {attempted=true,ok=false,count=0,last_attempt_at=attemptedAt,last_success_at=(string?)null,error=ex.GetType().Name};
   return rows;
  }
  status[key]=new {attempted=true,ok=true,count=rows.Count,last_attempt_at=attemptedAt,last_success_at=DateTimeOffset.UtcNow.ToString("O"),error=(string?)null};
  return rows;
 }
 private static List<Dictionary<string,object?>> QueryWmi(string q,IDictionary<string,object?> status,string key) {
  var rows=new List<Dictionary<string,object?>>();
  var attemptedAt=DateTimeOffset.UtcNow.ToString("O");
  try { var scope=new ManagementScope(@"\\.\root\wmi");scope.Connect();using var search=new ManagementObjectSearcher(scope,new ObjectQuery(q),QueryOptions());using var result=search.Get();
   foreach(ManagementObject item in result) using(item) {
    var row=new Dictionary<string,object?>(StringComparer.OrdinalIgnoreCase);
    foreach(PropertyData p in item.Properties){object? v=p.Value;if(v is Array a)v=a.Cast<object?>().Select(x=>x?.ToString()).ToArray();else if(v is not null&&v is not string&&v is not bool&&v is not int&&v is not long&&v is not uint&&v is not ulong)v=v.ToString();row[p.Name]=v;}
    rows.Add(row);
   }
  } catch(Exception ex) {
   status[key]=new {attempted=true,ok=false,count=0,last_attempt_at=attemptedAt,last_success_at=(string?)null,error=ex.GetType().Name};
   return rows;
  }
  status[key]=new {attempted=true,ok=true,count=rows.Count,last_attempt_at=attemptedAt,last_success_at=DateTimeOffset.UtcNow.ToString("O"),error=(string?)null};
  return rows;
 }
 private static List<Dictionary<string,object?>> Query(string q,IDictionary<string,object?> status,string key)=>QueryIn(@"\\.\root\cimv2",q,status,key);
 private static List<Dictionary<string,object?>> QueryIn(string ns,string q,IDictionary<string,object?> status,string key) {
  var rows=new List<Dictionary<string,object?>>();
  var attemptedAt=DateTimeOffset.UtcNow.ToString("O");
  try { var scope=new ManagementScope(ns); scope.Connect();
   using var search=new ManagementObjectSearcher(scope,new ObjectQuery(q),QueryOptions()); using var result=search.Get();
   foreach(ManagementObject item in result) using(item) {
    var row=new Dictionary<string,object?>(StringComparer.OrdinalIgnoreCase);
    foreach(PropertyData p in item.Properties) {
     object? v=p.Value;
     if(v is Array a) v=a.Cast<object?>().Select(x=>x?.ToString()).ToArray();
     else if(v is not null && v is not string && v is not bool && v is not int && v is not long && v is not uint && v is not ulong) v=v.ToString();
     row[p.Name]=v;
    } rows.Add(row);
   }
  } catch(Exception ex) {
   status[key]=new Dictionary<string,object?> {
    ["attempted"]=true,["ok"]=false,["count"]=0,["last_attempt_at"]=attemptedAt,["last_success_at"]=null,["error"]=ex.GetType().Name
   };
   return rows;
  }
  status[key]=new Dictionary<string,object?> {
   ["attempted"]=true,["ok"]=true,["count"]=rows.Count,["last_attempt_at"]=attemptedAt,
   ["last_success_at"]=DateTimeOffset.UtcNow.ToString("O"),["error"]=null
  };
  return rows;
 }
 private static object? Get(Dictionary<string,object?> d,string k)=>d.TryGetValue(k,out var v)?v:null;
 // WMI exposes DMTF values for DateTime properties. Keep the wire contract
 // independent of the workstation's display locale and emit ISO calendar dates.
 private static void NormalizeWmiDates(Dictionary<string,object?> row,params string[] fields) {
  foreach(var field in fields) if(row.TryGetValue(field,out var raw)&&raw is not null) row[field]=NormalizeWmiDate(raw);
 }
 private static string NormalizeWmiDate(object? value) {
  var raw=value?.ToString()?.Trim()??"";
  if(raw.Length==0) return "";
  try { return ManagementDateTimeConverter.ToDateTime(raw).ToString("yyyy-MM-dd",CultureInfo.InvariantCulture); }
  catch(Exception) { }
  if(DateTime.TryParse(raw,CultureInfo.InvariantCulture,DateTimeStyles.AllowWhiteSpaces,out var parsed)
     ||DateTime.TryParse(raw,CultureInfo.CurrentCulture,DateTimeStyles.AllowWhiteSpaces,out parsed))
   return parsed.ToString("yyyy-MM-dd",CultureInfo.InvariantCulture);
  return "";
 }
 private static int? IntegerValue(Dictionary<string,object?> row,string key) =>
  int.TryParse(Get(row,key)?.ToString(),NumberStyles.Integer,CultureInfo.InvariantCulture,out var parsed)?parsed:null;
 private static string NormalizeMac(string? raw) {
  var value=(raw??"").Trim();
  var isMac=Regex.IsMatch(value,@"\A[0-9A-Fa-f]{12}\z",RegexOptions.CultureInvariant)
   ||Regex.IsMatch(value,@"\A(?:[0-9A-Fa-f]{2}[:-]){5}[0-9A-Fa-f]{2}\z",RegexOptions.CultureInvariant)
   ||Regex.IsMatch(value,@"\A(?:[0-9A-Fa-f]{2}\.){5}[0-9A-Fa-f]{2}\z",RegexOptions.CultureInvariant)
   ||Regex.IsMatch(value,@"\A(?:[0-9A-Fa-f]{4}\.){2}[0-9A-Fa-f]{4}\z",RegexOptions.CultureInvariant);
  if(!isMac) return "";
  return value.Replace(":","").Replace("-","").Replace(".","").ToUpperInvariant();
 }
 private static string FirstIpv4(object? value) {
  if(value is null) return "";
  IEnumerable<string?> values=value is IEnumerable<string> many?(IEnumerable<string?>)many:new string?[]{value.ToString()};
  foreach(var candidate in values) {
   var text=candidate??"";
   foreach(Match match in Regex.Matches(text,@"(?<![\d.])(?:\d{1,3}\.){3}\d{1,3}(?![\d.])",RegexOptions.CultureInvariant))
    if(IPAddress.TryParse(match.Value,out var parsed)&&parsed.AddressFamily==AddressFamily.InterNetwork) return parsed.ToString();
   if(IPAddress.TryParse(text.Trim(),out var direct)&&direct.AddressFamily==AddressFamily.InterNetwork) return direct.ToString();
  }
  return "";
 }
 private static void RecordLldpSelection(IDictionary<string,object?> status,bool selected,string reason,int candidateCount,int? interfaceIndex,bool chassisIdIsMac,bool targetMacIsMac,bool? chassisIdMatchesTargetMac) {
  const string key="lldp|MSFT_NetLldpData";
  if(status.TryGetValue(key,out var value)&&value is Dictionary<string,object?> details) {
   details["selected_neighbor"]=selected;
   details["selection_reason"]=reason;
   details["selected_interface_index"]=interfaceIndex;
   details["selected_chassis_id_is_mac"]=chassisIdIsMac;
   details["target_mac_is_mac"]=targetMacIsMac;
   details["selected_chassis_id_matches_target_mac"]=chassisIdMatchesTargetMac;
  } else {
   status[key]=new Dictionary<string,object?> {
    ["attempted"]=true,["ok"]=false,["count"]=candidateCount,["error"]=reason,
    ["selected_neighbor"]=selected,["selection_reason"]=reason,["selected_interface_index"]=interfaceIndex,
    ["selected_chassis_id_is_mac"]=chassisIdIsMac,["target_mac_is_mac"]=targetMacIsMac,
    ["selected_chassis_id_matches_target_mac"]=chassisIdMatchesTargetMac
   };
  }
 }
 // The LLDP values must all come from the same received-neighbour row. Prefer
 // the row associated with the default-route interface; never silently mix fields
 // from different neighbours or pick the first of several unrelated rows.
 private static Dictionary<string,object?> ReadSwitchInfo(IDictionary<string,object?> status) {
  var info=new Dictionary<string,object?>(StringComparer.OrdinalIgnoreCase);
  foreach(var key in new[]{"system_name","management_ip","port_id","port_description","system_description","gateway_ip","gateway_mac","source"}) info[key]="";
  var gatewayIp="";
  int? defaultInterfaceIndex=null;
  var bestMetric=int.MaxValue;
  try {
   using var routes=new ManagementObjectSearcher(@"\\.\root\cimv2","SELECT NextHop,InterfaceIndex,Metric1 FROM Win32_IP4RouteTable WHERE Destination='0.0.0.0'",QueryOptions()).Get();
   foreach(ManagementBaseObject row in routes) using(row) {
    var hop=(row["NextHop"]?.ToString()??"").Trim();
    if(hop.Length==0||hop=="0.0.0.0") continue;
    var routeMetric=int.TryParse(row["Metric1"]?.ToString(),NumberStyles.Integer,CultureInfo.InvariantCulture,out var parsedMetric)?parsedMetric:int.MaxValue;
    var routeIndex=int.TryParse(row["InterfaceIndex"]?.ToString(),NumberStyles.Integer,CultureInfo.InvariantCulture,out var parsedIndex)?parsedIndex:(int?)null;
    if(gatewayIp.Length==0||routeMetric<bestMetric||(routeMetric==bestMetric&&!defaultInterfaceIndex.HasValue&&routeIndex.HasValue)) {
     gatewayIp=hop;
     defaultInterfaceIndex=routeIndex;
     bestMetric=routeMetric;
    }
   }
  } catch { }
  info["gateway_ip"]=gatewayIp;
  if(gatewayIp.Length>0&&defaultInterfaceIndex.HasValue) {
   try {
    using var adapters=new ManagementObjectSearcher(@"\\.\root\cimv2","SELECT InterfaceIndex,MACAddress FROM Win32_NetworkAdapterConfiguration WHERE IPEnabled=True",QueryOptions()).Get();
    foreach(ManagementBaseObject row in adapters) using(row) {
     if(!int.TryParse(row["InterfaceIndex"]?.ToString(),NumberStyles.Integer,CultureInfo.InvariantCulture,out var adapterIndex)||adapterIndex!=defaultInterfaceIndex.Value) continue;
     var mac=(row["MACAddress"]?.ToString()??"").Trim();
     if(NormalizeMac(mac)!=""){info["gateway_mac"]=mac.ToUpperInvariant();break;}
    }
   } catch { }
  }
  const string lldpKey="lldp|MSFT_NetLldpData";
  var lldp=QueryIn(@"\\.\root\StandardCimv2","SELECT * FROM MSFT_NetLldpData",status,lldpKey);
  Dictionary<string,object?>? best=null;
  var selectionReason="";
  var targetMac=NormalizeMac(info["gateway_mac"]?.ToString());
  var interfaceMatches=defaultInterfaceIndex.HasValue
   ?lldp.Where(row=>IntegerValue(row,"InterfaceIndex")==defaultInterfaceIndex.Value).ToList()
   :new List<Dictionary<string,object?>>();
  var chassisMacMatches=targetMac.Length==12
   ?lldp.Where(row=>NormalizeMac(Get(row,"ChassisId")?.ToString())==targetMac).ToList()
   :new List<Dictionary<string,object?>>();
  if(interfaceMatches.Count==1) {
   best=interfaceMatches[0];
   selectionReason="matched_default_interface";
  } else if(interfaceMatches.Count>1) {
   var interfaceAndMacMatches=targetMac.Length==12
    ?interfaceMatches.Where(row=>NormalizeMac(Get(row,"ChassisId")?.ToString())==targetMac).ToList()
    :new List<Dictionary<string,object?>>();
   if(interfaceAndMacMatches.Count==1) {
    best=interfaceAndMacMatches[0];
    selectionReason="matched_default_interface_and_chassis_mac";
   } else selectionReason="multiple_neighbors_for_default_interface";
  } else if(chassisMacMatches.Count==1) {
   best=chassisMacMatches[0];
   selectionReason="matched_chassis_mac";
  } else if(chassisMacMatches.Count>1) {
   selectionReason="multiple_neighbors_match_chassis_mac";
  }
  if(best is null&&selectionReason==""&&lldp.Count==1) {
   best=lldp[0];
   var soleChassisMac=NormalizeMac(Get(best,"ChassisId")?.ToString());
   selectionReason=soleChassisMac.Length!=12?"single_neighbor_chassis_id_not_mac":
    targetMac.Length!=12?"single_neighbor_no_target_mac":"single_neighbor_chassis_mac_mismatch";
  }
  if(selectionReason=="") {
   var queryFailed=false;
   if(status.TryGetValue(lldpKey,out var rawStatus)&&rawStatus is Dictionary<string,object?> queryStatus
      &&queryStatus.TryGetValue("ok",out var queryOk)&&queryOk is bool queryOkValue) queryFailed=!queryOkValue;
   selectionReason=lldp.Count==0?(queryFailed?"lldp_query_failed":"no_neighbors"):
    targetMac.Length==12?"multiple_neighbors_no_interface_or_chassis_mac_match":"multiple_neighbors_no_interface_match";
  }
  var chassisMac=best is null?"":NormalizeMac(Get(best,"ChassisId")?.ToString());
  bool? chassisIdMatchesTargetMac=best is not null&&targetMac.Length==12?chassisMac==targetMac:null;
  RecordLldpSelection(status,best is not null,selectionReason,lldp.Count,defaultInterfaceIndex,
   chassisMac.Length==12,targetMac.Length==12,chassisIdMatchesTargetMac);
  if(best is not null) {
   info["system_name"]=Get(best,"SystemName")?.ToString()?.Trim()??"";
   info["management_ip"]=FirstIpv4(Get(best,"ManagementAddresses"));
   info["port_id"]=Get(best,"PortId")?.ToString()?.Trim()??"";
   info["port_description"]=Get(best,"PortDescription")?.ToString()?.Trim()??"";
   info["system_description"]=Get(best,"SystemDescription")?.ToString()?.Trim()??"";
   if((string?)info["system_name"]!=""||(string?)info["port_id"]!=""||(string?)info["management_ip"]!="") info["source"]="lldp";
  }
  if((string?)info["management_ip"]==""&&gatewayIp.Length>0) {
   info["management_ip"]=gatewayIp;
   info["source"]="gateway";
  }
  return info;
 }
 private static string ReadMachineGuid(){try{return Microsoft.Win32.Registry.GetValue(@"HKEY_LOCAL_MACHINE\SOFTWARE\Microsoft\Cryptography","MachineGuid","")?.ToString()??"";}catch{return "";}}
 private static string StableId(params object?[] values){var s=string.Join("|",values.Select(v=>v?.ToString()?.Trim()).Where(v=>!string.IsNullOrWhiteSpace(v)));return Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(s))).ToLowerInvariant();}
 private static object[] ReadInstalledSoftware() {
  // The Agent runs as LocalSystem. CurrentUser would therefore inspect the service
  // account rather than the people using the workstation. Read machine-wide and
  // currently loaded user uninstall registries explicitly instead.
  var rows=new List<object>();
  var seen=new HashSet<string>(StringComparer.OrdinalIgnoreCase);
  var views=new[]{Microsoft.Win32.RegistryView.Registry64,Microsoft.Win32.RegistryView.Registry32};
  foreach(var view in views) {
   ReadUninstallBranch(Microsoft.Win32.RegistryHive.LocalMachine,view,
    @"SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall","machine",null,rows,seen);
   try {
    using var users=Microsoft.Win32.RegistryKey.OpenBaseKey(Microsoft.Win32.RegistryHive.Users,view);
    foreach(var sid in users.GetSubKeyNames()) {
     if(!System.Text.RegularExpressions.Regex.IsMatch(sid,@"^S-1-(?:5-21-(?:\d+-){3}\d+|12-1-(?:\d+-){3}\d+)$",System.Text.RegularExpressions.RegexOptions.CultureInvariant)) continue;
     ReadUninstallBranch(Microsoft.Win32.RegistryHive.Users,view,
      sid+@"\Software\Microsoft\Windows\CurrentVersion\Uninstall","user",sid,rows,seen);
    }
   } catch(Exception ex) when(ex is System.Security.SecurityException or UnauthorizedAccessException or IOException) { }
  }
  return rows.ToArray();
 }
 private static void ReadUninstallBranch(
  Microsoft.Win32.RegistryHive hive,
  Microsoft.Win32.RegistryView view,
  string subKey,
  string scope,
  string? userSid,
  List<object> rows,
  HashSet<string> seen) {
  try {
   using var root=Microsoft.Win32.RegistryKey.OpenBaseKey(hive,view);
   using var uninstall=root.OpenSubKey(subKey);
   if(uninstall is null) return;
   foreach(var name in uninstall.GetSubKeyNames()) {
    try {
     using var app=uninstall.OpenSubKey(name);
     var display=app?.GetValue("DisplayName")?.ToString()?.Trim();
     if(string.IsNullOrWhiteSpace(display)) continue;
     var version=app?.GetValue("DisplayVersion")?.ToString();
     var publisher=app?.GetValue("Publisher")?.ToString();
     var identity=string.Join("|",scope,userSid??"",display,publisher??"",version??"",name);
     if(!seen.Add(identity)) continue;
     rows.Add(new {
      name=display,registry_key=name,version,publisher,
      install_date=app?.GetValue("InstallDate")?.ToString(),
      scope,user_sid=userSid,registry_view=view.ToString()
     });
    } catch(Exception ex) when(ex is System.Security.SecurityException or UnauthorizedAccessException or IOException) { }
   }
  } catch(Exception ex) when(ex is System.Security.SecurityException or UnauthorizedAccessException or IOException) { }
 }
}
