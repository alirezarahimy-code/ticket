#!/usr/bin/env python3
"""Build a 1.63.13 overlay preserving the complete R13 sidebar/settings files."""
import hashlib
import io
import json
from pathlib import Path
import sys
import zipfile

ROOT = Path(__file__).resolve().parents[1]
NAME = 'ticket-update-1.63.13-request-center-polish-20261206.zip'
PATHS = [
    'lib/notify-users.php', 'modules/request-center/RequestCenterRepository.php',
    'modules/request-center/Pages/admin.php', 'modules/request-center/Pages/index.php',
    'modules/request-center/Pages/supervisor-workspace.php',
    'modules/request-center/Pages/workspace-metric.php',
]

def sha(blob):
    return hashlib.sha256(blob).hexdigest()


def build(base):
    raw = Path(base).read_bytes()
    if sha(raw) != '7ba8c9aa96ed3a0541a3f4cc02b4d4be904a8ea8677669ae89edf36f309d742a':
        raise ValueError('Expected original sidebar R13 ZIP')
    with zipfile.ZipFile(io.BytesIO(raw)) as z:
        manifest = json.loads(z.read('manifest.json'))
        files = {p: z.read('files/' + p) for p in manifest['files']}
    files.update({p: (ROOT / p).read_bytes() for p in PATHS})
    # Only known notification destinations are clickable. Keep the explicit mark-read form.
    index = files['index.php'].decode()
    old = '''        $target = notification_target_url($notification);
        echo '<div class="notification-item ' . ((int) $notification['is_read'] === 0 ? 'unread' : '') . '"><a href="' . $target . '"><strong>' . e($notification['title']) . '</strong><span>' . e($notification['body']) . '</span><small>' . e(jalali_date($notification['created_at'])) . ($notification['subject'] ? ' • ' . e($notification['subject']) : '') . '</small></a>';'''
    new = '''        $target = notification_target_url($notification);
        $hasDestination = $target !== 'index.php?page=notifications';
        echo '<div class="notification-item ' . ((int) $notification['is_read'] === 0 ? 'unread' : '') . '">'
            . ($hasDestination ? '<a href="' . e($target) . '">' : '<div>')
            . '<strong>' . e($notification['title']) . '</strong><span>' . e($notification['body']) . '</span><small>' . e(jalali_date($notification['created_at'])) . ($notification['subject'] ? ' • ' . e($notification['subject']) : '') . '</small>'
            . ($hasDestination ? '</a>' : '</div>');'''
    if index.count(old) != 1:
        raise ValueError('Expected one notification list item renderer')
    files['index.php'] = index.replace(old, new, 1).encode()
    manifest.update(name=NAME[:-4], revision='request-center-polish-1',
                    title='اصلاح اعلان‌ها و نمای مرکز درخواست‌ها روی ۱٫۶۳٫۱۳',
                    description='Request Center and notification UI fixes; preserves sidebar R13, no migrations.',
                    files=sorted(files), sha256={p: sha(v) for p,v in files.items()})
    output = ROOT / 'downloads' / NAME
    entries = {'manifest.json': json.dumps(manifest, ensure_ascii=False, indent=2).encode(),
               **{'files/' + p: v for p, v in files.items()}}
    with zipfile.ZipFile(output, 'w') as z:
        for path, data in sorted(entries.items()):
            z.writestr(zipfile.ZipInfo(path, (2026,12,6,0,0,0)), data, compress_type=zipfile.ZIP_DEFLATED)
    output.with_suffix('.zip.sha256').write_text(f'{sha(output.read_bytes())}  {NAME}\n')

if __name__ == '__main__':
    build(sys.argv[1])
