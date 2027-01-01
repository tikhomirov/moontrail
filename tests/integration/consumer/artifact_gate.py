#!/usr/bin/env python3
"""Verify externally pinned immutable archive and its complete extracted manifest."""
import argparse
import hashlib
import json
from pathlib import Path
import re
import stat
import zipfile

from build_dist import LEGACY, candidate_errors

LEGACY_LOGICAL_SHA256 = '685a51163665de9d355c38072f50a5918a7758186717c3bca58213d325cebd6f'
LEGACY_LOCAL_ARCHIVE_SHA256 = '31826755a9a8d7894f196566e0500e68f65a0c390bf6a4575f71b7961c338aa4'
MAX_ARCHIVE_BYTES = 64 * 1024 * 1024
MAX_EXPANDED_BYTES = 128 * 1024 * 1024


def sha256(data):
    return hashlib.sha256(data).hexdigest()


def logical_digest(entries):
    return sha256(json.dumps(entries, sort_keys=True, separators=(',', ':')).encode())


def verify_dist(path, source_sha, archive_sha256, manifest_sha256=None, *, legacy=False):
    invalid = 'Externally pinned dist identity mismatch'
    if not re.fullmatch('[a-f0-9]{40}', source_sha) or not re.fullmatch('[a-f0-9]{64}', archive_sha256):
        raise ValueError(invalid)
    if legacy != (source_sha == LEGACY):
        raise ValueError('Historical mode must use exact published 1.3.2 SHA')
    if manifest_sha256 is not None and not re.fullmatch('[a-f0-9]{64}', manifest_sha256):
        raise ValueError('Invalid external manifest SHA256')
    path = Path(path).resolve(strict=True)
    metadata_path = path / 'manifest.json'
    archive_path = path / f'moontrail-{source_sha}.zip'
    if not metadata_path.is_file() or metadata_path.is_symlink() or not archive_path.is_file() or archive_path.is_symlink():
        raise ValueError('Missing regular immutable artifact files')
    if metadata_path.stat().st_size > 1024 * 1024 or archive_path.stat().st_size > MAX_ARCHIVE_BYTES:
        raise ValueError('Artifact too large')
    metadata_bytes = metadata_path.read_bytes()
    if manifest_sha256 is not None and sha256(metadata_bytes) != manifest_sha256:
        raise ValueError('External manifest SHA256 mismatch')
    manifest = json.loads(metadata_bytes)
    raw = archive_path.read_bytes()
    if (manifest.get('source_sha') != source_sha or manifest.get('archive') != archive_path.name
            or manifest.get('package') != 'tikhomirov/moontrail' or manifest.get('dist_sha256') != archive_sha256
            or sha256(raw) != archive_sha256 or manifest.get('dist_sha1') != hashlib.sha1(raw).hexdigest()
            or manifest.get('bytes') != len(raw)):
        raise ValueError(invalid)
    entries, contents, seen, size = {}, {}, set(), 0
    prefix = f'moontrail-{source_sha}'
    with zipfile.ZipFile(archive_path) as archive:
        if archive.comment != source_sha.encode('ascii'):
            raise ValueError('Archive commit comment mismatch')
        for member in archive.infolist():
            name = member.filename.rstrip('/')
            parts = name.split('/')
            mode = member.external_attr >> 16
            if (not name or name in seen or '\\' in name or ':' in name or '\x00' in name
                    or parts[0] != prefix or any(part in ('', '.', '..') for part in parts)):
                raise ValueError('Unsafe or duplicate ZIP entry')
            seen.add(name)
            if member.is_dir():
                if not (stat.S_ISDIR(mode) or (member.create_system == 0 and member.external_attr == 0x10)):
                    raise ValueError('Unexpected ZIP directory type')
                continue
            if len(parts) < 2 or not (stat.S_ISREG(mode) or (member.create_system == 0 and member.external_attr == 0)):
                raise ValueError('Unexpected ZIP nonregular file')
            size += member.file_size
            if size > MAX_EXPANDED_BYTES:
                raise ValueError('Expanded archive too large')
            relative = '/'.join(parts[1:])
            data = archive.read(member)
            entries[relative] = {'sha256': sha256(data), 'bytes': len(data)}
            contents[relative] = data
    if entries != manifest.get('files'):
        raise ValueError('Complete archive file manifest mismatch')
    if legacy:
        if len(entries) != 132 or logical_digest(entries) != LEGACY_LOGICAL_SHA256:
            raise ValueError('Historical 1.3.2 logical file manifest mismatch')
    else:
        errors = candidate_errors(entries, contents)
        if errors:
            raise ValueError('Candidate archive completeness/policy verification failed')
    return path, manifest


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('dist', type=Path)
    parser.add_argument('--sha', required=True)
    parser.add_argument('--sha256', required=True)
    parser.add_argument('--manifest-sha256', required=True)
    parser.add_argument('--legacy', action='store_true')
    args = parser.parse_args()
    _, manifest = verify_dist(args.dist, args.sha, args.sha256, args.manifest_sha256, legacy=args.legacy)
    print(f'PASS external artifact pins and complete archive bytes: {manifest["source_sha"]}, {len(manifest["files"])} files')


if __name__ == '__main__':
    main()
