<?php
declare(strict_types=1);

/** Wrap server-rendered, permission-filtered navigation without changing the topbar. */
function quick_sidebar_render(string $mainItems, string $accountItems, string $logoutItem): string
{
    // Namespace their generated classes and IDs to isolate topbar styles and controls.
    $names = ['navbar','menu','has-submenu','nav-dropdown','arrow','submenu','notification-item','notification-link','logout','logout-form','logout-link','back-to-system-link','icon-svg'];
    $style = static function (string $html) use ($names): string {
        $html = preg_replace_callback('/\bclass="([^"]*)"/', static function (array $match) use ($names): string {
            $classes = explode(' ', $match[1]);
            return 'class="' . implode(' ', array_map(static fn(string $c): string => in_array($c, $names, true) ? 'qs-' . $c : $c, $classes)) . '"';
        }, $html) ?? '';
        return preg_replace('/\b(id|aria-controls)="([a-z][a-z0-9_-]*)"/i', '$1="qs-nav-$2"', $html) ?? '';
    };
    // Only reports and management keep their permission-filtered children here.
    $topLevel = static function (string $html): string {
        return preg_replace_callback('~<details class="nav-dropdown"><summary aria-controls="([^"]+)"[^>]*>(.*?)<span class="arrow"[^>]*></span></summary><ul class="submenu"[^>]*>\s*<li><a href="([^"]+)".*?</details>~s',
            static fn(array $m): string => in_array($m[1], ['menu-reports', 'menu-management'], true)
                ? $m[0] : '<a href="' . $m[3] . '">' . $m[2] . '</a>', $html) ?? '';
    };
    $mainItems = $topLevel($mainItems);
    return '<aside id="qs-panel" class="qs-panel" aria-labelledby="qs-title">'
        . '<header class="qs-head">'
        . '<div class="qs-heading"><strong id="qs-title">دسترسی سریع</strong><small>منوی سامانه</small></div>'
        . '<button type="button" class="qs-toggle" aria-controls="qs-items" aria-expanded="true" aria-label="جمع کردن دسترسی سریع"><span aria-hidden="true">&gt;</span></button></header>'
        . '<label class="qs-search"><span class="qs-search-icon" aria-hidden="true">⌕</span><input type="search" placeholder="جست‌وجو در منو" aria-label="جست‌وجو در منو" autocomplete="off"></label>'
        . '<div class="qs-scroll" id="qs-items"><nav aria-label="بخش‌های سامانه"><p class="qs-caption">سامانه</p><ul class="qs-menu">' . $style($mainItems) . '</ul></nav>'
        . '<nav aria-label="حساب کاربری"><p class="qs-caption">حساب کاربری</p><ul class="qs-menu">' . $style($accountItems) . '</ul></nav>'
        . '<p class="qs-empty" role="status" hidden>موردی پیدا نشد</p></div><div class="qs-foot"><ul class="qs-menu">' . $style($logoutItem) . '</ul></div></aside><div id="qs-tooltip" class="qs-tooltip" aria-hidden="true" hidden></div>';
}
