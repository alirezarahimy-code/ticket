<?php
declare(strict_types=1);
// Isolated action and form fixture; no production bootstrap or writes.
define('APP_ROOT', $argv[1]);
function cfg($key, $default) { return $GLOBALS['scenario'] === 'override' ? false : $default; }
function setting($key, $default) { return $GLOBALS['scenario'] === 'topbar' ? 'topbar' : $default; }
function csrf_field() { return '<input type="hidden" name="csrf" value="fixture">'; }
function require_csrf() { if (($_POST['csrf'] ?? '') !== 'fixture') throw new DomainException('csrf'); }
function post_value($key) { return $_POST[$key] ?? ''; }
function require_login() { return ['id'=>1]; }
function require_permission($permission) {
    if ($permission !== 'settings.general_edit' || $GLOBALS['scenario'] === 'denied') throw new DomainException('forbidden');
}
function save_setting($key, $value) { $GLOBALS['writes'][$key] = $value; }
function flash($type, $message) { $GLOBALS['flashType'] = $type; }
function redirect($location) { throw new DomainException($location); }
function verify($ok, $message) { if (!$ok) throw new RuntimeException($message); }
require APP_ROOT . '/lib/quick-sidebar.php';
require APP_ROOT . '/lib/http-post.php';
foreach (['topbar','sidebar','invalid','denied','csrf','override'] as $scenario) {
    $writes = []; $flashType = null;
    $card = quick_sidebar_settings_card();
    if ($scenario === 'override') verify(!str_contains($card,'type="radio"'), 'override must be read-only');
    else {
        $selected = $scenario === 'topbar' ? 'topbar' : 'sidebar';
        verify(substr_count($card,'type="radio"') === 2 && str_contains($card,'value="'.$selected.'"'.($selected === 'topbar' ? ' required' : '').' checked'), 'incorrect radio state');
    }
    $_POST = ['action'=>'save_settings','settings_section'=>'navigation_style','app_navigation_style'=>$scenario === 'invalid' ? ['sidebar'] : ($scenario === 'topbar' ? 'topbar' : 'sidebar')];
    if ($scenario !== 'csrf') $_POST['csrf'] = 'fixture';
    $action = 'save_settings';
    try {
        post_context_begin();
        require APP_ROOT . '/actions/settings-actions.php';
        throw new RuntimeException('expected redirect or denial');
    } catch (DomainException $e) {
        $expected = match ($scenario) {'csrf'=>'csrf','denied'=>'forbidden',default=>'index.php?page=settings#general'};
        verify($e->getMessage() === $expected, 'wrong redirect or denial');
    }
    $canSave = in_array($scenario,['topbar','sidebar'],true);
    verify($writes === ($canSave ? ['app_navigation_style'=>$scenario] : []), 'unexpected setting write');
    verify($flashType === ($canSave ? 'success' : (in_array($scenario,['invalid','override'],true) ? 'error' : null)), 'unexpected feedback');
    echo "OK $scenario\n";
}
