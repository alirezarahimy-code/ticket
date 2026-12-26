#!/usr/bin/env python3
"""Extract the exact SDK 10 build shipped in the previous R14 revision."""
from hashlib import sha256
from pathlib import Path
import json
import sys
from zipfile import ZipFile

ROOT = Path(__file__).resolve().parents[2]
SOURCE = ROOT / 'downloads/ticket-update-1.63.13-complete-hwi-r14.zip'
PREFIX = 'files/modules/hardware-inventory/agent/publish/win-x64/'
SHA = '6ecf23b737503b707412a2c9433d59456bcc72f414226648112436dc2021c7f4'


def main(out):
    with ZipFile(SOURCE) as package:
        files = {p: package.read(PREFIX+p) for p in ('agent-manifest.json', 'HardwareInventory.Agent.exe', 'appsettings.json')}
    manifest = json.loads(files['agent-manifest.json'])
    if sha256(files['HardwareInventory.Agent.exe']).hexdigest() != SHA or manifest['exe_sha256'] != SHA or manifest['dotnet_sdk'] != '10.0.405':
        raise ValueError('Agent does not match the verified SDK 10.0.405 build')
    out.mkdir(parents=True)  # refuse a directory that already exists
    for name, data in files.items():
        (out / name).write_bytes(data)
    print(f'Extracted three publish files; verified EXE SHA-256: {SHA}')


if __name__ == '__main__':
    main(Path(sys.argv[1]))
