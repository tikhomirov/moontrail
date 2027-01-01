#!/usr/bin/env python3
"""Pass independent trusted build outputs to each complete consumer suite."""
import argparse
import os
from pathlib import Path
import subprocess
import sys

HERE = Path(__file__).resolve().parent
FIXTURES = HERE.parent
sys.path.insert(0, str(FIXTURES))
from artifact_gate import LEGACY, verify_dist


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('suite', choices=('compatibility', 'browser', 'upgrade', 'roundtrip'))
    parser.add_argument('artifacts', type=Path)
    parser.add_argument('output', type=Path)
    parser.add_argument('--sha', required=True)
    parser.add_argument('--sha256', required=True)
    parser.add_argument('--manifest-sha256', required=True)
    parser.add_argument('--old-sha', required=True)
    parser.add_argument('--old-sha256', required=True)
    parser.add_argument('--old-manifest-sha256', required=True)
    parser.add_argument('--jobs', type=int, choices=range(1,5), default=2)
    args = parser.parse_args()
    if subprocess.check_output(['git','rev-parse','HEAD'], text=True).strip() != args.sha:
        raise ValueError('Consumer checkout source must equal trusted build SHA')
    if args.old_sha != LEGACY:
        raise ValueError('Wrong historical released commit')
    dist, _ = verify_dist(args.artifacts/'candidate', args.sha, args.sha256, args.manifest_sha256)
    old, _ = verify_dist(args.artifacts/'legacy', args.old_sha, args.old_sha256, args.old_manifest_sha256, legacy=True)
    pins = ['--sha', args.sha, '--sha256', args.sha256, '--manifest-sha256', args.manifest_sha256]
    if args.suite == 'compatibility':
        command = [str(FIXTURES/'run-q1b-matrix.py'), str(dist), str(args.output), '--jobs', str(args.jobs)]
    elif args.suite == 'browser':
        command = [str(FIXTURES/'browser/run-matrix.py'), str(dist), str(args.output), os.environ['MOONTRAIL_BROWSER_TOOLS'], '--jobs', str(args.jobs)]
    elif args.suite == 'upgrade':
        command = [str(FIXTURES/'upgrade/run-matrix.py'), str(old), str(dist), str(args.output), '--old-sha256', args.old_sha256, '--old-manifest-sha256', args.old_manifest_sha256]
    else:
        command = [str(FIXTURES/'roundtrip/run-matrix.py'), str(dist), str(args.output)]
    subprocess.run(['python3', *command, *pins], check=True, env={**os.environ,'PYTHONDONTWRITEBYTECODE':'1'})


if __name__ == '__main__':
    main()
