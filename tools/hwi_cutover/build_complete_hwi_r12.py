#!/usr/bin/env python3
"""Build a staging updater from the pinned Complete ZIP and CI Windows publish."""
import hashlib
import json
from pathlib import Path
import re
import sys
import tempfile
import zipfile

from prepare_complete_hwi_r12 import PREFIX, prepare

NAME = 'ticket-update-1.63.13-complete-hwi-r12.zip'
PUBLISH = PREFIX + 'agent/publish/win-x64/'
EXE = 'HardwareInventory.Agent.exe'


def sha(data):
    return hashlib.sha256(data).hexdigest()


def build(base, ci, out):
    ci, out = Path(ci), Path(out)
    with tempfile.TemporaryDirectory() as temp:
        changed = prepare(base, Path(temp) / 'changes')
    with zipfile.ZipFile(base) as z:
        manifest = json.loads(z.read('manifest.json'))
        files = {p: z.read('files/' + p) for p in manifest['files']}
        migrations = {p: z.read('migrations/' + p) for p in manifest['migrations']}
    agent = ci / PUBLISH
    exe = (agent / EXE).read_bytes()
    new_hash, old_hash = sha(exe), sha(files[PUBLISH + EXE])
    built = json.loads((agent / 'agent-manifest.json').read_bytes())
    if (not exe.startswith(b'MZ') or new_hash == old_hash or built['exe_sha256'] != new_hash
            or built['version'] != '1.63.13' or built['runtime'] != 'win-x64'
            or not re.fullmatch(r'10\.0\.\d+', built['dotnet_sdk']) or not built['built_at']):
        raise ValueError('Invalid or stale .NET 10 Agent build')
    source = PREFIX + 'agent/HardwareInventory.Agent/Program.cs'
    if (ci / source).read_bytes() != changed[source].encode():
        raise ValueError('Staged build does not contain the expected patched Program.cs')
    if {item['name'] for item in built['files']} != {EXE, 'appsettings.json'}:
        raise ValueError('Unexpected published Agent file set')
    for item in built['files']:
        data = (agent / item['name']).read_bytes()
        if sha(data) != item['sha256'] or len(data) != item['bytes']:
            raise ValueError('Agent publish file mismatch')
        files[PUBLISH + item['name']] = data
    files[PUBLISH + 'agent-manifest.json'] = (agent / 'agent-manifest.json').read_bytes()
    installer = files['Install-Inventory.ps1']
    if installer.count(old_hash.encode()) != 1:
        raise ValueError('Installer does not pin exactly one prior Agent hash')
    files['Install-Inventory.ps1'] = installer.replace(old_hash.encode(), new_hash.encode(), 1)
    changes_status = '\nنسخهٔ آزمایشی نصب: Agent ویندوز x64 با ‎.NET 10 ساخته و آزمون دود اجرا شده است. این بسته READY نیست و روی سرور اصلی آزمون نشده است.\n'
    changed['00-READ-ME-FIRST-1.63.13-FA.txt'] = (
        'به‌روزرسانی تجمیعی ۱٫۶۳٫۱۳ — بازبینی HWI R12\n' + changes_status
        + 'قبل از نصب پشتیبان بگیرید. ZIP را بدون استخراج با به‌روزرسان رسمی روی ۱٫۶۳٫۱۲ R25 یا ۱٫۶۳٫۱۳ این شاخه نصب کنید.\n'
        + 'این بسته اصلاحات Complete و نسخهٔ بازسازی‌شدهٔ Agent را دارد. صف آزمایشی همچنان غیرفعال و SQL بدون تغییر است. Agent امضای Authenticode ندارد.\n'
        + 'Agent قدیمی شبکه خودکار جایگزین نمی‌شود. استقرار فقط پس از آزمون یک دستگاه و بررسی HTTPS و ثبت هویت انجام شود.\n')
    files.update({p: value.encode() for p, value in changed.items()})
    manifest.update(name=NAME[:-4], revision='complete-hwi-r12', release_status='STAGING_CANDIDATE',
                    title='به‌روزرسانی تجمیعی ۱٫۶۳٫۱۳ با اصلاحات HWI R12',
                    description='Complete baseline plus HWI fixes and rebuilt Windows .NET 10 Agent. No new migrations.',
                    files=sorted(files), sha256={p: sha(blob) for p, blob in files.items()})
    if any(old_hash.encode() in blob for blob in files.values()):
        raise ValueError('A file still references the previous Agent hash')
    entries = {'manifest.json': json.dumps(manifest, ensure_ascii=False, indent=2).encode(),
               **{'files/' + p: blob for p, blob in files.items()},
               **{'migrations/' + p: blob for p, blob in migrations.items()}}
    out.mkdir(parents=True, exist_ok=True)
    zip_path = out / NAME
    with zipfile.ZipFile(zip_path, 'w') as z:
        for p, data in sorted(entries.items()):
            z.writestr(zipfile.ZipInfo(p, (2026, 12, 6, 0, 0, 0)), data, compress_type=zipfile.ZIP_DEFLATED, compresslevel=6)
    with zipfile.ZipFile(zip_path) as z:
        if z.testzip() is not None or any(sha(z.read('files/' + p)) != h for p, h in manifest['sha256'].items()):
            raise ValueError('Generated archive failed integrity check')
        for p, blob in migrations.items():
            if z.read('migrations/' + p) != blob or z.read('files/migrations/' + p) != blob:
                raise ValueError('Migration bytes changed')
    zip_path.with_suffix('.zip.sha256').write_text(f'{sha(zip_path.read_bytes())}  {NAME}\n', encoding='ascii')
    print(f'Validated {len(files)} files; Agent SHA-256: {new_hash}')


if __name__ == '__main__':
    build(*sys.argv[1:])
