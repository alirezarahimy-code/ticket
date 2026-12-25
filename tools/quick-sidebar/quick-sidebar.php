<?php
declare(strict_types=1);

/** Wrap server-rendered, permission-filtered navigation without changing the topbar. */
function quick_sidebar_render(string $mainItems, string $requestNav, string $accountItems, string $logoutItem): string
{
    // Both menus are emitted by the application's existing PHP navigation renderers.
    // Namespace their generated classes and IDs to isolate topbar styles and controls.
    $names = ['navbar','menu','has-submenu','nav-dropdown','arrow','submenu','notification-item','notification-link','logout','logout-form','logout-link','back-to-system-link','icon-svg'];
    $style = static function (string $html) use ($names): string {
        $html = preg_replace_callback('/\bclass="([^"]*)"/', static function (array $match) use ($names): string {
            $classes = explode(' ', $match[1]);
            return 'class="' . implode(' ', array_map(static fn(string $c): string => in_array($c, $names, true) ? 'qs-' . $c : $c, $classes)) . '"';
        }, $html) ?? '';
        return preg_replace('/\b(id|aria-controls)="([a-z][a-z0-9_-]*)"/i', '$1="qs-nav-$2"', $html) ?? '';
    };
    return '<button type="button" class="qs-launch" id="qs-launch" aria-controls="qs-panel" aria-haspopup="dialog" hidden>'
        . '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg><span>دسترسی سریع</span></button>'
        . '<dialog id="qs-panel" class="qs-panel" aria-labelledby="qs-title" hidden>'
        . '<div class="qs-glow" aria-hidden="true"></div><header class="qs-head"><span class="qs-emblem" aria-hidden="true">✦</span>'
        . '<div><strong id="qs-title">دسترسی سریع</strong><small>منوی سامانه</small></div>'
        . '<button type="button" class="qs-close" aria-label="بستن دسترسی سریع">×</button></header>'
        . '<label class="qs-search"><span class="qs-search-icon" aria-hidden="true">⌕</span><input type="search" placeholder="جست‌وجو در منو" aria-label="جست‌وجو در منو" autocomplete="off"></label>'
        . '<div class="qs-scroll"><nav aria-label="بخش‌های سامانه"><p class="qs-caption">سامانه</p><ul class="qs-menu">' . $style($mainItems) . '</ul></nav>'
        . '<section class="qs-center" aria-label="مرکز درخواست‌ها"><p class="qs-caption">مرکز درخواست‌ها</p>' . $style($requestNav) . '</section>'
        . '<nav aria-label="حساب کاربری"><p class="qs-caption">حساب کاربری</p><ul class="qs-menu">' . $style($accountItems) . '</ul></nav>'
        . '<p class="qs-empty" role="status" hidden>موردی پیدا نشد</p></div><div class="qs-foot"><ul class="qs-menu">' . $style($logoutItem) . '</ul></div></dialog>';
}
