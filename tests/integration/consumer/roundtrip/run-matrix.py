#!/usr/bin/env python3
"""Fresh installed package roundtrips and exact physical database/cache probes."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import signal
import subprocess
import time
import sys

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from artifact_gate import verify_dist
from matrix_evidence import failed_lane

HERE = Path(__file__).resolve().parent
LANES = [(driver, backend, 'no') for driver in ('sqlite', 'mysql', 'pgsql') for backend in ('database', 'spatie')] + [('pgsql', 'spatie', 'yes')]


def name(lane):
    driver, backend, redis = lane
    return f'{driver}-{backend}' + ('-redis' if redis == 'yes' else '')


def run_lane(lane, dist, output):
    driver, backend, redis = lane
    label = name(lane)
    start = time.monotonic()
    evidence = output / label
    print('RUN', label, flush=True)
    with (output / (label + '.log')).open('w') as log:
        proc = subprocess.Popen(['sh', str(HERE / 'run-lane.sh'), str(dist), driver, backend, str(evidence), redis], stdout=log, stderr=subprocess.STDOUT, start_new_session=True)
        try:
            rc = proc.wait(timeout=600)
        except subprocess.TimeoutExpired:
            os.killpg(proc.pid, signal.SIGTERM)
            try:
                proc.wait(timeout=20)
            except subprocess.TimeoutExpired:
                os.killpg(proc.pid, signal.SIGKILL)
                proc.wait()
            rc = 124
    row = {'lane': label, 'driver': driver, 'backend': backend, 'redis': redis == 'yes', 'status': 'BLOCKED' if rc == 124 else 'FAIL', 'exit': rc, 'seconds': round(time.monotonic()-start, 1)}
    if rc == 0 and (evidence / 'status.txt').is_file() and (evidence / 'status.txt').read_text().strip() == 'PASS':
        try:
            read = lambda filename: json.loads((evidence / (filename + '.json')).read_text())
            fresh, atomic, retained = read('fresh-roundtrip'), read('atomic-failure'), read('retention-restart')
            lock_hash = hashlib.sha256((evidence / 'consumer.lock').read_bytes()).hexdigest()
            checks = [fresh['verified_pairs'] == 3, fresh['rollback_version'] == 4, sorted(fresh['metadata_object_keys']) == ['token', 'visible'],
                      all(fresh[key] for key in ('protected_unchanged', 'stale_denied', 'scope_denied', 'no_rules_denied', 'replay_denied', 'raw_clean')),
                      atomic['host_abort_unchanged'], atomic['version_veto_unchanged'], atomic['save_veto_unchanged'], atomic['post_commit_events'] == 0,
                      atomic['state'] == fresh['state'], retained['retired_claim'], retained['old_payloads_pruned'], retained['verified_new_version'] == 5,
                      retained['protected_preserved'], retained['raw_clean'], retained['state']['high_water'] == 5,
                      retained['runtime']['lock_sha256'] == lock_hash,
                      'Q1E_PRIVATE_' not in (output / (label + '.log')).read_text(errors='replace')]
            if backend == 'spatie' and redis == 'no':
                checks.append((evidence / 'ledger-probe.passed').read_text() == 'PASS')
            if redis == 'yes':
                actual = read('redis-app')
                checks.extend([(evidence / 'cache-probe.passed').read_text() == 'PASS', actual['value'] == 42, actual['computations'] == 1, bool(actual['redis']), actual['phpredis'] == '6.2.0'])
            if all(checks):
                row['status'] = 'PASS'
                row['runtime'] = retained['runtime']
        except (OSError, ValueError, KeyError, TypeError) as error:
            row['evidence_error'] = type(error).__name__
            failed_lane(evidence, rc, 'FAIL', error=error)
    if row['status'] != 'PASS':
        failed_lane(evidence, rc, row['status'])
    print(row['status'], label, row['seconds'], flush=True)
    return row


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('dist', type=Path)
    parser.add_argument('output', type=Path)
    parser.add_argument('--sha', required=True)
    parser.add_argument('--sha256', required=True)
    parser.add_argument('--manifest-sha256')
    parser.add_argument('--lane', action='append')
    args = parser.parse_args()
    dist, _ = verify_dist(args.dist, args.sha, args.sha256, args.manifest_sha256)
    lanes = [lane for lane in LANES if not args.lane or name(lane) in args.lane]
    if not lanes or (args.lane and len(lanes) != len(args.lane)):
        raise SystemExit('Unknown frozen lane')
    out = args.output.resolve()
    out.mkdir(mode=0o700, parents=True, exist_ok=False)
    data = {'source_sha': args.sha, 'dist_sha256': args.sha256, 'full_matrix': not args.lane, 'manifest_sha256': hashlib.sha256((dist/'manifest.json').read_bytes()).hexdigest(), 'results': []}
    for lane in lanes:
        data['results'].append(run_lane(lane, dist, out))
        temp = out / 'matrix-results.tmp'
        temp.write_text(json.dumps(data, indent=2) + '\n')
        temp.replace(out / 'matrix-results.json')
    if any(row['status'] != 'PASS' for row in data['results']):
        raise SystemExit(1)


if __name__ == '__main__':
    main()
