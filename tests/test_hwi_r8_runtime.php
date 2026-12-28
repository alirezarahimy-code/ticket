<?php
declare(strict_types=1);
$module = dirname(__DIR__).'/modules/hardware-inventory/';
foreach (['Ingest','Profile','Views','Dashboard'] as $name) require_once $module.$name.'.php';
set_error_handler(static function(int $errno,string $message,string $file,int $line): never {
    throw new ErrorException($message,0,$errno,$file,$line);
});
function verify_r8(bool $ok,string $what): void {
    if (!$ok) throw new RuntimeException($what);
    echo "OK $what\n";
}
function save_setting(string $name,string $value): void { $GLOBALS['r8settings'][$name]=$value; }
function current_user(): array { return ['username'=>'unrelated-viewer']; }
foreach ([['C:\\hwi-inbox','C:\\hwi-inbox'],['d:/inbox/','d:\\inbox'],['E:/','E:\\'],['\\\\server\\share\\inbox','\\\\server\\share\\inbox'],['C:hwi-inbox',''],['hwi-inbox',''],['C:\\a\\..\\b',''],['C:\\a\\.. \\b',''],['\\\\server','']] as [$path,$expected]) {
    verify_r8(hwi_inbox_clean_path($path)===$expected,'path validation '.json_encode($path));
}
$GLOBALS['r8settings']=[];
verify_r8(hwi_save_inbox_policy('1','1','C:/hwi-inbox') && $GLOBALS['r8settings']===['hwi_inbox_dir'=>'C:\\hwi-inbox','hwi_inbox_enabled'=>'1','hwi_inbox_require_ad_host'=>'1'],'local folder and enabled state stored together');
$previous=$GLOBALS['r8settings'];
verify_r8(!hwi_save_inbox_policy('0','0','C:relative') && $GLOBALS['r8settings']===$previous,'invalid path does not change settings');
verify_r8(hwi_save_inbox_policy('1','1','') && $GLOBALS['r8settings']['hwi_inbox_dir']==='', 'blank path resets to default');

final class R8ReportRows extends RuntimeException {
    public function __construct(public array $rows) { parent::__construct('Fixture exporter intercepted'); }
}
function hwi_excel_download(string $name,string $title,array $head,iterable $rows): never {
    throw new R8ReportRows(is_array($rows) ? $rows : iterator_to_array($rows,false));
}
$db = new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE users(id INT, username TEXT, full_name TEXT, first_name TEXT, last_name TEXT);
CREATE TABLE hardware_inventory_profiles(agent_id INT, profile_json TEXT, updated_by INT);
CREATE TABLE hardware_inventory_agents(id INT, hostname TEXT, is_enabled INT, last_seen_at TEXT);
CREATE TABLE hardware_inventory_snapshots(id INT, agent_id INT, captured_at TEXT, payload_json TEXT);
INSERT INTO users VALUES(1,'editor-fixture','','Stored','Editor');
INSERT INTO hardware_inventory_profiles VALUES(1,'{}',1);
INSERT INTO hardware_inventory_agents VALUES(1,'EDITED-PC',1,NULL),(2,'UNEDITED-PC',1,NULL);
INSERT INTO hardware_inventory_snapshots VALUES(1,1,'2026-12-06','{}'),(2,2,'2026-12-06','{}');");
verify_r8(hwi_profile_auto_values([],hwi_profile_last_editor($db,1))['registrar_name']==='editor-fixture - Stored Editor','stored first and last name fallback');
try { hwi_report_profiles($db); } catch (R8ReportRows $report) {
    [$edited,$unedited]=$report->rows;
    verify_r8(in_array('editor-fixture - Stored Editor',$edited,true) && !in_array('editor-fixture - Stored Editor',$unedited,true) && !in_array('unrelated-viewer',$unedited,true),'full report attributes only the stored editor');
}
try { hwi_report_incomplete($db); } catch (R8ReportRows $report) {
    [$edited,$unedited]=$report->rows;
    verify_r8(!str_contains($edited[4],'آخرین ویرایشگر شناسنامه') && str_contains($unedited[4],'آخرین ویرایشگر شناسنامه'),'incomplete report only flags missing editors');
}
restore_error_handler();
echo "PASS: R8 Inbox settings and both report data paths.\n";
