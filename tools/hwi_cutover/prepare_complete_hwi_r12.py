#!/usr/bin/env python3
"""Prepare only modified sources, never an installable ZIP or a published executable."""
import hashlib
from pathlib import Path
import sys
import zipfile

BASE = '03f29f929cc049d055dab56acd1a465e822f4b6ce45dd31749fe99bcdf6427d5'
PREFIX = 'modules/hardware-inventory/'
ROOT = Path(__file__).resolve().parents[2]


def replace_once(text, old, new):
    if text.count(old) != 1:
        raise ValueError(f'Unexpected source anchor: {old}')
    return text.replace(old, new, 1)


def prepare(archive, output):
    archive, output = Path(archive), Path(output)
    if hashlib.sha256(archive.read_bytes()).hexdigest() != BASE:
        raise ValueError('Expected the exact complete 1.63.13 ZIP')
    changed = {}
    with zipfile.ZipFile(archive) as z:
        def update(path, old, new):
            relative = PREFIX + path
            text = z.read('files/' + relative).decode()
            changed[relative] = replace_once(text, old, new)

        update('agent/HardwareInventory.Agent/Program.cs',
               'builder.Services.AddHttpClient<InventoryTransport>(client => client.Timeout = TimeSpan.FromSeconds(30));',
               'builder.Services.AddHttpClient<InventoryTransport>(client => client.Timeout = TimeSpan.FromSeconds(30))\n'
               '    // Inventory credentials must never be forwarded to a redirect destination.\n'
               '    .ConfigurePrimaryHttpMessageHandler(() => new HttpClientHandler { AllowAutoRedirect = false });')
        update('Handover.php', '''            . $input('recipient_personnel_number', 'شماره پرسنلی', (string) $context['fields']['recipient_personnel_number'])
            . $input('recipient_phone', 'شماره تماس', (string) $context['fields']['recipient_phone'])''', '''            . ($canManage
                ? $input('recipient_personnel_number', 'شماره پرسنلی', (string) $context['fields']['recipient_personnel_number'])
                    . $input('recipient_phone', 'شماره تماس', (string) $context['fields']['recipient_phone'])
                : '')''')
        update('README-FA.md',
               'هیچ کد GPL/AGPL از این پروژه‌ها وارد ماژول نشده است. در صورت افزودن کد یا باینری ثالث، نسخه، فایل مجوز، copyright و اعلان‌های وابستگی باید پیش از توزیع ثبت شوند.',
               'بخش‌هایی از کد استخراج دیسک، از جمله `DiskInventory.cs`، از GLPI Agent با مجوز GNU GPL v2 مشتق شده‌اند. مسیر فایل‌ها و منشأ کد در `THIRD-PARTY-NOTICES.md` آمده است. انتشار باینری Agent مستلزم همراه‌کردن اطلاعیهٔ مجوز و فراهم‌کردن سورس متناظر طبق GPL است.')
        update('THIRD-PARTY-NOTICES.md',
               'The referenced upstream inventory projects (Windows Inventory Lite, Marco, GLPI Agent, osquery, OCS Inventory and Wazuh) were used as architectural/field-coverage references only. Their implementation code is not vendored here.',
               'Windows Inventory Lite, Marco, osquery, OCS Inventory and Wazuh were reviewed as references only. GLPI Agent is also an implementation source for the GPL v2 derivatives identified below, including the C# disk inventory code compiled into the Agent.')
        path = PREFIX + 'THIRD-PARTY-NOTICES.md'
        changed[path] = replace_once(changed[path], '## Upstream projects reviewed (not included in this distribution)',
                                     '## Upstream projects reviewed (GLPI-derived portions listed separately below)')
    changed['00-READ-ME-FIRST-1.63.13-FA.txt'] = (ROOT / 'docs/releases/HWI-R12-SOURCE-STATUS-FA.txt').read_text(encoding='utf-8')
    output.mkdir(parents=True, exist_ok=False)
    for relative, text in changed.items():
        destination = output / relative
        destination.parent.mkdir(parents=True, exist_ok=True)
        destination.write_text(text, encoding='utf-8', newline='\n')
    return changed


if __name__ == '__main__':
    for path in prepare(*sys.argv[1:]):
        print(path)
