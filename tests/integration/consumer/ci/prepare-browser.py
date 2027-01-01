#!/usr/bin/env python3
"""Prepare pinned portable Chrome for Testing and Node-locked browser tools."""
import argparse
import hashlib
import json
from pathlib import Path
import shlex
import shutil
import subprocess

from browser_identity import valid_chrome_version

HERE = Path(__file__).resolve().parent
LOCK = json.loads((HERE / 'runtime-lock.json').read_text())


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('output', type=Path)
    parser.add_argument('--archive', type=Path, help='Use previously downloaded exact pinned Chrome ZIP')
    args = parser.parse_args()
    root = args.output.resolve()
    root.mkdir(mode=0o700, parents=True, exist_ok=False)
    if subprocess.check_output(['node', '--version'], text=True).strip() != 'v' + LOCK['node']:
        raise ValueError('Node version differs from frozen browser runtime')
    archive = root / 'chrome-linux64.zip'
    expected = LOCK['chrome']
    if args.archive:
        shutil.copyfile(args.archive.resolve(strict=True), archive)
    else:
        subprocess.run(['curl', '--proto', '=https', '--tlsv1.2', '--fail', '--location', '--silent', '--show-error', '--max-time', '180', expected['url'], '-o', str(archive)], check=True)
    if hashlib.file_digest(archive.open('rb'), 'sha256').hexdigest() != expected['sha256']:
        raise ValueError('Chrome archive SHA256 differs from frozen public artifact')
    subprocess.run(['unzip', '-q', str(archive), '-d', str(root)], check=True)
    archive.unlink()
    chrome = root / 'chrome-linux64' / 'chrome'
    actual = subprocess.check_output([str(chrome), '--version'], text=True)
    if not valid_chrome_version(actual, expected["version"]):
        raise ValueError('Chrome binary version differs from frozen public artifact')
    tools = root / 'tools'
    import os
    subprocess.run(['sh', str(HERE.parent / 'browser' / 'prepare-tools.sh'), str(tools)], check=True, env={**os.environ, 'MOONTRAIL_CHROME': str(chrome)})
    (root / 'browser.env').write_text(f'export MOONTRAIL_CHROME={shlex.quote(str(chrome))}\nexport MOONTRAIL_BROWSER_TOOLS={shlex.quote(str(tools))}\n')
    (root / 'browser-runtime.json').write_text(json.dumps({'node': LOCK['node'], 'chrome': actual.rstrip(' \r\n'), 'chrome_sha256': expected['sha256'], 'npm_lock_sha256': hashlib.file_digest((tools / 'package-lock.json').open('rb'), 'sha256').hexdigest()}, indent=2) + '\n')
    print('PASS pinned physical browser runtime and exact npm dependency lock')


if __name__ == '__main__':
    main()
