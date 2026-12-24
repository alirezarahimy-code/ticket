#!/usr/bin/env python3
"""Fresh-install package from pinned main and the published r25 update only."""
import hashlib
import io
import json
from pathlib import Path, PurePosixPath
import subprocess
import tarfile
import zipfile

ROOT = Path(__file__).resolve().parents[1]
MAIN = '8e5c0eb8c8f21f1e84bb6753344e6bdf457cf49b'
UPDATE = 'ticket-update-1.63.12-r25-cumulative-non-hwi-food-warning-styling-20261206.zip'
UPDATE_SHA = '60ad3bfa03ea0bf6a4a11d0f068ecb66bbbf5e5c6c44db62aca11e54a2b51351'
OUTPUT = 'ticket-full-1.63.12-r25-fresh-install-20261206.zip'
EXCLUDED = {'downloads', 'updates', 'patches', 'preview', 'benchmark-results', '.github', '.cursor', 'download-r34'}
PRIVATE_NAMES = {'config.php', 'installed.lock', '.env', 'credentials.json', '.netrc'}


def git(*args):
    return subprocess.check_output(['git', *args], cwd=ROOT)


def sha(data):
    return hashlib.sha256(data).hexdigest()


def main():
    paths = [p for p in git('ls-tree', '--name-only', MAIN).decode().splitlines()
             if p not in EXCLUDED and p not in PRIVATE_NAMES and not p.endswith(('.zip', '.sha256'))]
    with tarfile.open(fileobj=io.BytesIO(git('archive', MAIN, '--', *paths))) as tar:
        files = {m.name: tar.extractfile(m).read() for m in tar if m.isfile()
                 and not m.name.endswith(('.zip', '.sha256')) and PurePosixPath(m.name).name not in PRIVATE_NAMES}
    raw = (ROOT / 'downloads' / UPDATE).read_bytes()
    if sha(raw) != UPDATE_SHA:
        raise ValueError('Unexpected r25 checksum')
    with zipfile.ZipFile(io.BytesIO(raw)) as z:
        manifest = json.loads(z.read('manifest.json'))
        assert manifest['version'] == '1.63.12'
        for f in manifest['files']:
            data = z.read('files/' + f)
            assert sha(data) == manifest['sha256'][f], f
            files[f] = data
        for migration in manifest['migrations']:
            files['migrations/' + migration] = z.read('migrations/' + migration)
    for path in ('schema.sql', 'install-empty-db.sql'):
        original = files[path].rstrip()
        assert b'idx_food_monthly_invoice_finalized' in original and b'finalized_at DATETIME' in original
        assert b'042-food-invoice-finalization-state.sql' in original
        assert b'CREATE TABLE IF NOT EXISTS food_absence_excuse_events' not in original
        files[path] = (original + b'\n\n' + files['migrations/051-food-absence-excuses.sql'].rstrip() +
            b"\n\nINSERT IGNORE INTO schema_updates (version, migration) VALUES\n"
            b"    ('1.63.12', '051-food-absence-excuses.sql');\n")
    files['00-FRESH-INSTALL-1.63.12-r25-FA.txt'] = '''نصب اولیهٔ سامانه — ۱٫۶۳٫۱۲ ویرایش r25

این بسته، نصب کامل از صفر است؛ آن را در بخش به‌روزرسانی سامانه بارگذاری نکنید.
۱. پوشهٔ ticket را در مسیر وب‌سرور استخراج کنید (مثلاً htdocs در XAMPP).
۲. Apache و MySQL/MariaDB را روشن کنید و نشانی /ticket/install.php را باز کنید.
۳. یک پایگاه دادهٔ تازه و خالی انتخاب کنید. روی پایگاه دادهٔ عملیاتی یا پوشهٔ نصب موجود استخراج نکنید.
۴. مراحل پایگاه داده، تنظیمات اختیاری LDAP و ساخت مدیر اصلی را کامل کنید.

طرح نصب اولیه جدول غیبت موجه و ساختار نهایی‌سازی فاکتور را دارد؛ SQL جداگانه برای این دو لازم نیست.
برای استفاده از عملیات دامین، چاپ غذا و Worker، تنظیمات مرتبط را پس از نصب مطابق نیاز محیط انجام دهید.
حقوق دسترسی، گزارش غایبین، هشدار و نمایش تقویم مطابق بستهٔ رسمی r25 هستند.
ماژول ناوگان و ماژول مستقل موجودی سخت‌افزار (Agent/Collector) در این بسته نیستند.
'''.encode('utf-8')
    assert {'index.php','install.php','schema.sql','install-empty-db.sql','config.sample.php','.htaccess'} <= files.keys()
    assert files['VERSION'].strip() == b'1.63.12'
    assert not any('fleet' in f.lower() or 'hardware-inventory' in f.lower() for f in files)
    out = ROOT / 'downloads' / OUTPUT
    with zipfile.ZipFile(out, 'w', zipfile.ZIP_DEFLATED, compresslevel=6) as z:
        for name, data in sorted(files.items()):
            stamp = zipfile.ZipInfo('ticket/' + name, (2026, 12, 6, 0, 0, 0))
            stamp.external_attr = 0o644 << 16
            z.writestr(stamp, data, compress_type=zipfile.ZIP_DEFLATED, compresslevel=6)
    checksum = sha(out.read_bytes())
    out.with_suffix('.zip.sha256').write_text(f'{checksum}  {OUTPUT}\n', encoding='ascii')
    print(out, len(files), checksum)


if __name__ == '__main__':
    main()
