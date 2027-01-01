#!/usr/bin/env python3
"""Trusted build job: exact checked-out Git source and frozen released ancestor."""
import argparse
import hashlib
import json
from pathlib import Path
import subprocess
import sys

HERE = Path(__file__).resolve().parent
FIXTURES = HERE.parent
sys.path.insert(0, str(FIXTURES))
from artifact_gate import LEGACY, verify_dist


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('sha')
    parser.add_argument('output', type=Path)
    parser.add_argument('--github-output', type=Path)
    args = parser.parse_args()
    root = HERE.parents[3]
    git = lambda *values: subprocess.check_output(['git', '-C', str(root), *values], text=True).strip()
    if git('rev-parse', 'HEAD') != args.sha or git('status', '--porcelain'):
        raise ValueError('Build requires exact clean checked-out source SHA')
    if git('rev-parse', 'refs/tags/1.3.2^{commit}') != LEGACY:
        raise ValueError('Published 1.3.2 tag no longer matches pinned immutable commit')
    out = args.output.resolve()
    out.mkdir(mode=0o700, parents=True, exist_ok=False)
    for name, sha, extra in [('candidate', args.sha, []), ('legacy', LEGACY, ['--legacy'])]:
        path = out / name
        subprocess.run(['python3', str(FIXTURES/'build_dist.py'), sha, str(path), *extra], check=True)
    pins = {}
    for name, sha in [('candidate', args.sha), ('legacy', LEGACY)]:
        path = out/name
        raw = (path/'manifest.json').read_bytes()
        metadata = json.loads(raw)
        manifest_sha = hashlib.sha256(raw).hexdigest()
        verify_dist(path, sha, metadata['dist_sha256'], manifest_sha, legacy=name=='legacy')
        prefix = '' if name=='candidate' else 'old_'
        pins.update({prefix+'sha': sha, prefix+'sha256': metadata['dist_sha256'], prefix+'manifest_sha256': manifest_sha})
    (out/'pins.json').write_text(json.dumps(pins, indent=2, sort_keys=True)+'\n')
    if args.github_output is not None:
        with args.github_output.open('a') as stream:
            for key, value in pins.items():
                stream.write(f'{key}={value}\n')
    print(json.dumps(pins, sort_keys=True))


if __name__ == '__main__':
    main()
