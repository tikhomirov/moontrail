#!/usr/bin/env python3
"""Build and validate a reproducible Composer distribution from an immutable Git commit."""

import argparse
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import re
import stat
import subprocess
import tempfile
import zipfile

ROOT = Path(__file__).resolve().parents[3]
LEGACY = '74633bfa87523cf4b8b851ac22012f9ffea7377a'
PUBLIC_FILES = {
    'ABOUT.md', 'CHANGELOG.md', 'GUIDE.md', 'GUIDE.ru.md', 'LICENSE.md',
    'README.md', 'README.ru.md', 'composer.json',
    'docs/security-record-boundary.md', 'docs/upgrade.md',
}
PUBLIC_DIRECTORIES = {'src', 'config', 'database', 'lang', 'routes', 'resources'}
REQUIRED = PUBLIC_FILES | {
    'config/moontrail.php', 'src/MoonTrailServiceProvider.php',
    'routes/moontrail.php', 'resources/assets/moontrail.css',
    'resources/assets/moontrail-banner.jpg', 'resources/assets/moontrail-logo.svg',
    'resources/boost/skills/moontrail-integration/SKILL.md', 'resources/boost/guidelines/core.blade.php',
}
LEGACY_REQUIRED = {'composer.json', 'README.md', 'LICENSE.md', 'config/moontrail.php',
                   'src/MoonTrailServiceProvider.php', 'routes/moontrail.php'}
FORBIDDEN_NAMES = {'vendor', 'node_modules', '.git', '.gitignore', '.gitattributes', '.github',
                   '.idea', '.vscode', '.opencode', '.claude', '.bb', '.agents', '.worktrees',
                   'tests', 'TASKS.md', 'PROGRESS.md', 'AGENTS.md', 'CLAUDE.md', 'composer.lock',
                   'auth.json', 'credentials.json', 'secrets.json', 'composer-auth.json', 'id_rsa', 'id_ed25519'}


def digest(data: bytes, algorithm='sha256') -> str:
    return hashlib.new(algorithm, data).hexdigest()


def git(*args: str) -> bytes:
    env = {**os.environ, 'GIT_CONFIG_NOSYSTEM': '1', 'GIT_CONFIG_GLOBAL': '/dev/null'}
    return subprocess.check_output(['git', '-C', str(ROOT), '-c', 'core.attributesFile=/dev/null', *args], env=env)


def tracked_files(sha: str) -> dict:
    tree = {}
    for row in git('ls-tree', '-r', '-z', sha).split(b'\x00'):
        if row:
            meta, path = row.split(b'\t', 1)
            tree[path.decode('utf-8')] = meta.split(b' ', 1)[0]
    return tree


def archive_manifest(archive: Path, sha: str) -> tuple[dict, dict]:
    prefix = f'moontrail-{sha}'
    contents = {}
    entries = {}
    seen = set()
    tree = tracked_files(sha)
    with zipfile.ZipFile(archive) as z:
        if z.comment != sha.encode('ascii'):
            raise ValueError('Git archive commit comment mismatch')
        if z.testzip() is not None:
            raise ValueError('Archive CRC verification failed')
        for entry in z.infolist():
            name = entry.filename.rstrip('/')
            parts = name.split('/')
            mode = entry.external_attr >> 16
            if (not name or name in seen or '\\' in name or any(p in ('', '.', '..') for p in parts)
                    or parts[0] != prefix or ':' in name or '\x00' in name):
                raise ValueError(f'Unsafe/duplicate archive member: {entry.filename!r}')
            seen.add(name)
            if entry.is_dir():
                if not (stat.S_ISDIR(mode) or (entry.create_system == 0 and entry.external_attr == 0x10)):
                    raise ValueError(f'Invalid directory mode: {name}')
                continue
            if not (stat.S_ISREG(mode) or (entry.create_system == 0 and entry.external_attr == 0)) or len(parts) < 2:
                raise ValueError(f'Non-regular archive member: {name}')
            path = '/'.join(parts[1:])
            if tree.get(path) not in (b'100644', b'100755'):
                raise ValueError(f'Exported Git tree entry is not a regular file: {path}')
            data = z.read(entry)
            entries[path] = {'sha256': digest(data), 'bytes': len(data)}
            contents[path] = data
    return dict(sorted(entries.items())), contents


def public_allowed(path: str) -> bool:
    parts = path.split('/')
    return ((path in PUBLIC_FILES or parts[0] in PUBLIC_DIRECTORIES)
            and not any(p in FORBIDDEN_NAMES or p.startswith('.') or p.endswith(('.pem', '.key', '.p12', '.log'))
                        or p.endswith('-PLAN.md') for p in parts))


def candidate_errors(entries: dict, contents: dict, expected_tracked: set | None = None) -> list[str]:
    files = set(entries)
    errors = []
    for path in sorted(files):
        if not public_allowed(path):
            errors.append(f'Unexpected distribution file: {path}')
    for path in sorted(REQUIRED - files):
        errors.append(f'Missing required public file: {path}')
    # Every eligible tracked runtime/public file must be present, not merely a
    # representative file per directory. An accidental export-ignore is fatal.
    if expected_tracked is not None:
        for path in sorted(expected_tracked - files - REQUIRED):
            errors.append(f'Missing tracked public runtime file: {path}')
    for folder in PUBLIC_DIRECTORIES:
        if not any(path.startswith(folder + '/') for path in files):
            errors.append(f'Missing runtime directory: {folder}')
    # Check relative Markdown file/image links in public docs, including linked
    # Boost skill docs. External links and same-file section anchors are separate.
    for path, data in contents.items():
        if not path.endswith('.md'):
            continue
        for target in re.findall(r'!?\[[^\]\n]+\]\(([^)\s]+)\)', data.decode('utf-8')):
            target = target.split('#', 1)[0]
            if not target or re.match(r'^[a-zA-Z][a-zA-Z0-9+.-]*:', target):
                continue
            target_path = PurePosixPath(path).parent / target
            parts = []
            for part in target_path.parts:
                if part == '..':
                    if not parts:
                        break
                    parts.pop()
                elif part != '.':
                    parts.append(part)
            else:
                if '/'.join(parts) in files:
                    continue
            errors.append(f'Broken/unsafe public relative link: {path} -> {target}')
    return errors


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('sha', help='Full exact immutable commit SHA')
    parser.add_argument('output', type=Path, help='Fresh output directory')
    parser.add_argument('--legacy', action='store_true', help='Record the genuine 1.3.2 historical manifest without rewriting its old export rules')
    args = parser.parse_args()
    if not re.fullmatch(r'[0-9a-f]{40}', args.sha) or git('rev-parse', '--verify', f'{args.sha}^{{commit}}').decode().strip() != args.sha:
        raise SystemExit('Expected exact immutable Git commit SHA')
    if args.legacy != (args.sha == LEGACY):
        raise SystemExit('Legacy manifest mode is restricted to the exact 1.3.2 commit')
    local_attributes = Path(git('rev-parse', '--git-path', 'info/attributes').decode().strip())
    if not local_attributes.is_absolute():
        local_attributes = ROOT / local_attributes
    if local_attributes.is_file() and local_attributes.stat().st_size:
        raise SystemExit('Local info/attributes can change an immutable archive; use a clean clone without overrides')
    args.output.mkdir(parents=True, exist_ok=False)
    archive = args.output / f'moontrail-{args.sha}.zip'
    command = ('archive', '--format=zip', f'--prefix=moontrail-{args.sha}/', args.sha)
    archive.write_bytes(git(*command))
    with tempfile.TemporaryDirectory() as temp:
        second = Path(temp) / 'repeat.zip'
        second.write_bytes(git(*command))
        if archive.read_bytes() != second.read_bytes():
            raise SystemExit('Non-deterministic Git archive bytes')
        entries, contents = archive_manifest(archive, args.sha)
        repeated, _ = archive_manifest(second, args.sha)
        if entries != repeated:
            raise SystemExit('Non-deterministic extracted manifest')
    errors = candidate_errors(entries, contents, {path for path in tracked_files(args.sha) if public_allowed(path)})
    if args.legacy:
        if any(any(p.startswith('.env') or p.endswith(('.pem', '.key', '.p12')) or p in {'auth.json', 'credentials.json', 'secrets.json', 'composer-auth.json', 'id_rsa', 'id_ed25519', '.npmrc', '.netrc'} for p in path.split('/')) for path in entries):
            raise SystemExit('Historical archive contains a credential-like file; do not prepare it for consumption')
        missing = LEGACY_REQUIRED - set(entries)
        if missing:
            raise SystemExit(f'Missing historical required files: {sorted(missing)}')
    elif errors:
        raise SystemExit('\n'.join(errors))
    metadata = {'source_sha': args.sha, 'package': 'tikhomirov/moontrail',
                'git_version': git('--version').decode().strip(),
                'archive': archive.name, 'dist_sha256': digest(archive.read_bytes()),
                'dist_sha1': digest(archive.read_bytes(), 'sha1'), 'bytes': archive.stat().st_size,
                'files': entries, 'legacy_export_differences': errors if args.legacy else []}
    (args.output / 'manifest.json').write_text(json.dumps(metadata, indent=2, sort_keys=True) + '\n')
    print(f'PASS deterministic dist {args.sha}, {len(entries)} files, SHA256={metadata["dist_sha256"]}')
    if args.legacy:
        print(f'Historical 1.3.2 preserved unchanged ({len(errors)} differences against new candidate export policy).')


if __name__ == '__main__':
    main()
