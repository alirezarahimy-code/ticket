#!/usr/bin/env python3
"""Build an optional, no-migration quick sidebar for the exact HWI R8 shell."""
import hashlib
import io
import json
from pathlib import Path
import sys
import zipfile

ROOT = Path(__file__).resolve().parents[1]
NAME = 'ticket-update-1.63.13-quick-sidebar-preview-r11-20261206.zip'


def digest(data):
    return hashlib.sha256(data).hexdigest()


def build(base):
    raw = Path(base).read_bytes()
    if digest(raw) != '64d86d9d6ccfb20e1da19ba05d5239348b9bf9b3a002c80a4682a5a8d72c5ed7':
        raise ValueError('The builder requires the original 1.63.13 R8 ZIP.')
    with zipfile.ZipFile(io.BytesIO(raw)) as z:
        shell = z.read('files/lib/render.php').decode()

    def change(old, new):
        nonlocal shell
        if shell.count(old) != 1:
            raise ValueError(old)
        shell = shell.replace(old,new,1)

    change("    $brandTools = '';", "    $sidebarEnabled = $user !== null && (bool) cfg('app.quick_sidebar_enabled', true);\n    $sidebar = '';\n    $brandTools = '';")
    change("e($bodyPageClass)", "e($bodyPageClass . ($sidebarEnabled ? ' qs-docked' : ''))")
    change(". '</head><body class=", ". ($sidebarEnabled ? '<link rel=\"stylesheet\" href=\"assets/quick-sidebar.css?v=11\">' : '') . '</head><body class=")
    change('''        if ($isRequestCenterEntry) {
            require_once dirname(__DIR__) . '/modules/request-center/lib/navigation.php';
            request_center_render_navigation($user, $menuLink, $menuIcon);
        } else {''', '''        $requestNav = null;
        if ($isRequestCenterEntry) {
            require_once dirname(__DIR__) . '/modules/request-center/lib/navigation.php';
            if ($sidebarEnabled) {
                ob_start();
                try {
                    request_center_render_navigation($user, $menuLink, $menuIcon);
                    $requestNav = (string) ob_get_contents();
                } finally {
                    ob_end_clean();
                }
            } else {
                request_center_render_navigation($user, $menuLink, $menuIcon);
            }
        }
        if (!$isRequestCenterEntry || $sidebarEnabled) {''')
    change("if (user_can($user, 'reports.view')) {", "if (!$sidebarEnabled && user_can($user, 'reports.view')) {")
    change("$submenuLink('index.php?page=activity-log', 'لاگ سامانه')",
           "$submenuLink('index.php?page=activity-log', "
           "(!$sidebarEnabled || user_can($user, 'logs.view')) ? 'لاگ سامانه' : 'فعالیت کاربران و ممیزی')")
    begin = "        $menuItems[] = '<li class=\"logout\"><form method=\"post\" class=\"logout-form\">"
    if shell.count(begin) != 1:
        raise ValueError('Expected the stock logout form.')
    start = shell.index(begin)
    end = shell.index('\n',start)
    original = shell[start:end]
    change(original,original.replace('$menuItems[] =','$logoutItem =',1)+'''
        if ($sidebarEnabled) {
            require_once __DIR__ . '/quick-sidebar.php';
            $sidebarLogout = str_replace('<form method="post"', '<form method="post" action="index.php"', $logoutItem);
            $sidebar = quick_sidebar_render(implode('', $menuItems), $sidebarLogout, $requestNav);
        }
        $menuItems[] = $logoutItem;
        if (!$isRequestCenterEntry) {''')
    change("        echo '<nav class=\"navbar\" aria-label=\"ناوبری اصلی\"><ul class=\"menu\">' . implode('', $menuItems) . '</ul></nav>';\n        }", "        if (!$sidebarEnabled) {\n        echo '<nav class=\"navbar\" aria-label=\"ناوبری اصلی\"><ul class=\"menu\">' . implode('', $menuItems) . '</ul></nav>';\n        }\n        }\n        }")
    change("      echo '</div></header><div class=\"content-wrap\">';", "      echo '</div></header>' . $sidebar . ($sidebarEnabled ? '<script defer src=\"assets/quick-sidebar.js?v=11\"></script>' : '') . '<div class=\"content-wrap\">';")
    source = ROOT / 'tools/quick-sidebar'
    files = {'VERSION': b'1.63.13\n', 'lib/render.php': shell.encode(),
             'lib/quick-sidebar.php': (source/'quick-sidebar.php').read_bytes(),
             'assets/quick-sidebar.css': (source/'quick-sidebar.css').read_bytes(),
             'assets/quick-sidebar.js': (source/'quick-sidebar.js').read_bytes(),
             'docs/QUICK-SIDEBAR-PREVIEW-FA.md': (source/'INSTALL-FA.md').read_bytes()}
    manifest = dict(name=NAME[:-4],version='1.63.13',requires_version='1.63.13',revision='quick-sidebar-preview-11',
                    title='پیش‌نمایش سایدبار دسترسی سریع روی ۱٫۶۳٫۱۳ R8',
                    description='Optional navigation UI for the R8 shell. No database migrations.',
                    release_status='STAGING_CANDIDATE',files=sorted(files),
                    sha256={p:digest(v) for p,v in files.items()},migrations=[])
    output=ROOT/'downloads'/NAME
    with zipfile.ZipFile(output,'w') as z:
        entries={'manifest.json':json.dumps(manifest,ensure_ascii=False,indent=2).encode(),**{'files/'+p:v for p,v in files.items()}}
        for p,v in sorted(entries.items()):
            z.writestr(zipfile.ZipInfo(p,(2026,12,6,0,0,0)),v,compress_type=zipfile.ZIP_DEFLATED,compresslevel=6)
    output.with_suffix('.zip.sha256').write_text(f'{digest(output.read_bytes())}  {NAME}\n')

if __name__=='__main__': build(sys.argv[1])
