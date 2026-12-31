#!/usr/bin/env python3
"""Run frozen physical PHP / installed Composer dist matrix, with bounded local workers."""

import argparse
from concurrent.futures import ThreadPoolExecutor, as_completed
import hashlib
import json
from pathlib import Path
import os
import re
import signal
import subprocess
import tempfile
import time

from artifact_gate import verify_dist
from matrix_evidence import failed_lane

FIXTURES = Path(__file__).resolve().parent
IMAGE_TAGS = {'8.2': os.environ.get('MOONTRAIL_PHP82_IMAGE', 'moontrail-q1-php:8.2'), '8.3': os.environ.get('MOONTRAIL_PHP83_IMAGE', 'moontrail-q1-php:8.3'), '8.4': os.environ.get('MOONTRAIL_PHP84_IMAGE', 'gpb-ci-php:8.4')}


def run_lane(lane, dist, output, cache, image_id):
    start = time.monotonic()
    name = lane['id']
    evidence = output / name
    lane_file = output / 'definitions' / f'{name}.json'
    lane_file.write_text(json.dumps(lane, indent=2) + '\n')
    command = ['sh', str(FIXTURES / 'run-dist-consumer.sh'), str(dist), image_id,
               lane['skeleton'], str(evidence), '', str(lane_file), str(cache)]
    print(f'RUN {name}', flush=True)
    status = 'FAIL'
    with (output / f'{name}.log').open('w') as log:
        process = subprocess.Popen(command, stdout=log, stderr=subprocess.STDOUT, start_new_session=True)
        try:
            rc = process.wait(timeout=480)
        except subprocess.TimeoutExpired:
            try:
                os.killpg(process.pid, signal.SIGTERM)
                process.wait(timeout=15)
            except subprocess.TimeoutExpired:
                os.killpg(process.pid, signal.SIGKILL)
                process.wait()
            rc = 124
            status = 'BLOCKED'
            log.write('\nTIMEOUT: bounded disposable lane stopped\n')
    runtime = None
    if rc == 0 and (evidence / 'status.txt').is_file():
        try:
            marker = (evidence / 'status.txt').read_text().strip()
            if marker == 'UPSTREAM-INCOMPATIBLE' and lane['expect_incompatible']:
                status = marker
            elif marker == 'SECURITY-BLOCKED' and lane.get('expect_security_block'):
                status = marker
            elif marker == 'PASS' and not lane['expect_incompatible'] and not lane.get('expect_security_block'):
                runtime = json.loads((evidence / 'runtime-versions.json').read_text())
                if runtime['php'].startswith(lane['php'] + '.') and runtime['framework'].lstrip('v') == lane['framework']:
                    status = 'PASS'
        except (OSError, ValueError, KeyError, TypeError) as error:
            failed_lane(evidence, rc, 'FAIL', error=error)
    if status in ('FAIL', 'BLOCKED'):
        failed_lane(evidence, rc, status)
    result = {**lane, 'status': status, 'exit': rc, 'seconds': round(time.monotonic() - start, 1),
              'image_id': image_id, 'runtime': runtime, 'log': f'{name}.log'}
    print(f'{status} {name} ({result["seconds"]} s)', flush=True)
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('dist', type=Path)
    parser.add_argument('output', type=Path)
    parser.add_argument('--sha', required=True)
    parser.add_argument('--sha256', required=True)
    parser.add_argument('--manifest-sha256')
    parser.add_argument('--jobs', type=int, default=3, choices=range(1, 5))
    parser.add_argument('--lane', action='append', help='Limit to exact frozen lane IDs (informational rerun, not a full matrix)')
    args = parser.parse_args()
    dist, _ = verify_dist(args.dist, args.sha, args.sha256, args.manifest_sha256)
    all_lanes = json.loads((FIXTURES / 'q1b-matrix.json').read_text())
    lanes = all_lanes if not args.lane else [lane for lane in all_lanes if lane['id'] in args.lane]
    if not lanes or (args.lane and set(args.lane) != {lane['id'] for lane in lanes}):
        raise SystemExit('Unknown frozen lane ID')
    output = args.output.resolve()
    output.mkdir(mode=0o700, parents=True, exist_ok=False)
    (output / 'definitions').mkdir()
    images = {}
    for php in sorted({lane['php'] for lane in lanes}):
        image_id = subprocess.check_output(['docker', 'image', 'inspect', '--format', '{{.Id}}', IMAGE_TAGS[php]], text=True).strip()
        images[php] = image_id
    metadata = {'source_sha': args.sha, 'dist_sha256': args.sha256, 'full_matrix': not args.lane, 'manifest_sha256': hashlib.sha256((dist/'manifest.json').read_bytes()).hexdigest(),
                'images': images, 'expected_lanes': lanes, 'results': []}
    result_file = output / 'matrix-results.json'
    result_file.write_text(json.dumps(metadata, indent=2) + '\n')
    with tempfile.TemporaryDirectory(prefix='moontrail-q1b-cache-') as cache_name, ThreadPoolExecutor(max_workers=args.jobs) as executor:
        jobs = {executor.submit(run_lane, lane, dist, output, Path(cache_name), images[lane['php']]): lane for lane in lanes}
        for job in as_completed(jobs):
            try:
                result = job.result()
            except Exception as error:
                lane = jobs[job]
                failed_lane(output / lane['id'], 1, 'FAIL', phase='runner', error=error)
                result = {**lane, 'status': 'FAIL', 'exit': 1, 'error_kind': type(error).__name__}
            metadata['results'].append(result)
            metadata['results'].sort(key=lambda row: row['id'])
            temp = result_file.with_suffix('.tmp')
            temp.write_text(json.dumps(metadata, indent=2) + '\n')
            temp.replace(result_file)
    counts = {status: sum(row['status'] == status for row in metadata['results']) for status in ('PASS', 'UPSTREAM-INCOMPATIBLE', 'SECURITY-BLOCKED', 'FAIL', 'BLOCKED')}
    print(json.dumps(counts), flush=True)
    if counts['FAIL'] or counts['BLOCKED'] or len(metadata['results']) != len(lanes):
        raise SystemExit(1)


if __name__ == '__main__':
    main()
