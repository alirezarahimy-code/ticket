namespace HardwareInventory.Agent;
public sealed class AgentOptions {
 public string Endpoint {get;set;}="";
 public string AgentId {get;set;}="";
 public int IntervalMinutes {get;set;}=1440;
 public int MaxQueuedSnapshots {get;set;}=10000;
 public string DataDirectory {get;set;}=@"C:\ProgramData\TicketHardwareInventory";
 public string CredentialFile {get;set;}="agent.token.dpapi";
 public bool AllowInsecureHttp {get;set;}=false;
}
