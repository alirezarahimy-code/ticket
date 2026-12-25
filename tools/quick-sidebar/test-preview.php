<?php
declare(strict_types=1);
// Run against an isolated assembled R8 + sidebar tree, never a production bootstrap.
$root = $argv[1];
$mode = $argv[2] ?? 'main';
if (in_array($mode, ['center','center-limited','center-disabled','center-topbar'], true)) define('REQUEST_CENTER_INDEPENDENT_ENTRY',true);
function cfg($key,$default=null){return $key==='app.quick_sidebar_enabled' && in_array(($GLOBALS['mode']??''), ['disabled','center-disabled'], true) ? false : $default;}
function setting($key,$default=null){return $key==='app_navigation_style' && in_array($GLOBALS['mode'], ['topbar','center-topbar'], true) ? 'topbar' : $default;}
function take_flash(){return [];}
function valid_choice($value,$options,$default){return $value;}
function notification_header_summary(...$unused){return ['unread'=>3,'latest'=>1];}
function app_theme_mode(){return 'light';}
function app_theme_toggle_markup(){return '';}
function sla_business_hours(){return ['weekend'=>[]];}
function e($value){return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}
function user_can($user,$permission){return $user['role']==='primary_admin' || ($user['role']==='audit_operator' && $permission==='audit.view') || ($user['role']==='backup_operator' && $permission==='backup.view') || in_array($permission,['ticket.create','ticket.view_own'],true);}
function user_can_any($u,$codes){foreach($codes as $code) if(user_can($u,$code)) return true; return false;}
function user_is_primary_admin($user){return $user['role']==='primary_admin';}
function is_admin_role($role){return $role==='primary_admin';}
function is_global_ticket_role($role){return $role==='primary_admin';}
function user_service_group($user){return 'hr';}
function food_ticket_is_allowed($user){return user_can($user,'food.manage');}
function csrf_field(){return '<input name="csrf" type="hidden" value="fixture">';}
function csrf_token(){return 'fixture';}
function verify_sidebar(bool $ok,string $text){if(!$ok) throw new RuntimeException($text);echo "OK $text\n";}
define("APP_ROOT",$root);
require $root.'/lib/render.php';
ob_start();
render_header('Fixture', $mode==='guest' ? null : ['role'=>match($mode){'limited','center-limited'=>'user','backup'=>'backup_operator','audit'=>'audit_operator',default=>'primary_admin'},'username'=>'fixture','id'=>1]);
$html=ob_get_clean();
if (($argv[3] ?? '') === '--html') { echo $html . '<main><button id="page-action" onclick="this.dataset.clicked=1">آزمایش صفحه</button><h1>نمای آزمایشی سامانه</h1></main></div></div></body></html>'; exit; }
if (in_array($mode,['guest','disabled','center-disabled','topbar','center-topbar'],true)) {
    verify_sidebar(!str_contains($html,'id="qs-panel"'),'no sidebar for guest or when disabled');
    if ($mode!=='guest') verify_sidebar(str_contains($html,'<nav class="navbar"'),'fallback topbar menu');
    exit;
}
preg_match('~<aside id="qs-panel".*?</aside>~s', $html, $parts);
$sidebar=$parts[0] ?? '';
verify_sidebar(str_contains($html,'</header><aside id="qs-panel"'),'docked sidebar outside existing header');
verify_sidebar(str_contains($sidebar,'action="index.php"') && str_contains($sidebar,'name="csrf"') && str_contains($sidebar,'name="action" value="logout"'),'real POST logout with CSRF');
if (in_array($mode, ['center','center-limited'], true)) {
    verify_sidebar(str_contains($sidebar, 'qs-nav-rc-menu-work') && str_contains($sidebar, 'request-center.php?page=new-ticket'), 'request-center work tree replaces main menu');
    verify_sidebar(str_contains($sidebar, '>بازگشت به سامانه</span>') && !str_contains($sidebar, 'index.php?page=backup') && !str_contains($sidebar, 'hardware-inventory.php'), 'back link present; no main menu entries');
    verify_sidebar(str_contains($sidebar, 'qs-nav-rc-menu-admin') === ($mode==='center'), 'request-center management respects permissions');
    verify_sidebar(str_contains($sidebar, 'request-center.php?page=reports') === ($mode==='center'), 'request-center report follows permissions');
    verify_sidebar(!str_contains(substr($html,0,strpos($html,'</header>')),'<nav'), 'no topbar menu in request center');
    exit;
}
verify_sidebar(str_contains($sidebar,'href="request-center.php"') && !str_contains($sidebar,'request-center.php?') && !str_contains($sidebar,'>کار من</span>'),'request center entry only');
verify_sidebar(!str_contains($sidebar,'page=profile') && !str_contains($sidebar,'page=release-notes'),'no profile, theme selector or release notes in sidebar');
verify_sidebar(!str_contains($sidebar,'index.php?page=reports'), 'request-center report not duplicated');
if ($mode==='audit') {
    verify_sidebar(str_contains($sidebar,'index.php?page=activity-log') && str_contains($sidebar,'فعالیت کاربران و ممیزی')
        && !str_contains($sidebar,'>لاگ سامانه</a>') && !str_contains($sidebar,'index.php?page=system-health'), 'audit only is distinctly labelled');
    exit;
}
if ($mode==='backup') {
    verify_sidebar(substr_count($sidebar,'<details')===1 && str_contains($sidebar,'>مدیریت</span>'),'backup permission alone shows management tree');
    verify_sidebar(str_contains($sidebar,'index.php?page=backup') && !str_contains($sidebar,'>تنظیمات</a>') && !str_contains($sidebar,'>گزارش‌ها</span>'),'backup permission exposes no unrelated entries');
    exit;
}
verify_sidebar(str_contains($sidebar,'index.php?page=backup') === ($mode!=='limited'),'backup visibility follows backup.view');
verify_sidebar(substr_count($sidebar,'<details') === ($mode==='limited'?0:2),'only reports and management are trees');
verify_sidebar(str_contains($sidebar,'>چارت‌ها</a>') === ($mode!=='limited') && str_contains($sidebar,'>تنظیمات</a>') === ($mode!=='limited'),'tree children retain permissions');
verify_sidebar(str_contains($sidebar,'>پشتیبانی</span>') === ($mode!=='limited'),'support retains permissions');
verify_sidebar(str_contains($sidebar,'>مدیریت</span>') === ($mode!=='limited'),'management retains permissions');
verify_sidebar(str_contains($sidebar,'hardware-inventory.php') === ($mode!=='limited'),'group heading uses first permitted destination');
preg_match_all('/\bid="([^"]+)"/',$html,$matches);
verify_sidebar(count($matches[1])===count(array_unique($matches[1])),'no duplicate IDs');
$header=substr($html,0,strpos($html,'</header>'));
verify_sidebar(!str_contains($header,'<nav') && !str_contains($header,'class="menu"'),'no topbar navigation markup');
verify_sidebar(str_contains($header,'class="brand"') && str_contains($header,'class="profile-shortcut"'),'header and profile remain');
if ($mode!=='center') verify_sidebar(str_contains($header,'page=profile#appearance') && str_contains($header,'global-search'),'theme selector and search remain');
