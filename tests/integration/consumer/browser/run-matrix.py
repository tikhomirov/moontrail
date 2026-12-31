#!/usr/bin/env python3
"""Verify frozen physical browser lanes against externally pinned immutable dist."""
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
import sys

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from artifact_gate import verify_dist
from matrix_evidence import failed_lane

HERE = Path(__file__).resolve().parent
IMAGES = {'8.2': os.environ.get('MOONTRAIL_PHP82_IMAGE', 'moontrail-q1-php:8.2'), '8.3': os.environ.get('MOONTRAIL_PHP83_IMAGE', 'moontrail-q1-php:8.3'), '8.4': os.environ.get('MOONTRAIL_PHP84_IMAGE', 'gpb-ci-php:8.4')}


def run_lane(lane, dist, output, cache, image, tools):
    start = time.monotonic()
    name = lane['id']
    evidence = output / name
    definition = output / 'definitions' / (name + '.json')
    definition.write_text(json.dumps(lane, indent=2) + '\n')
    print('RUN', name, flush=True)
    with (output / (name + '.log')).open('w') as log:
        proc = subprocess.Popen(['sh', str(HERE / 'run-lane.sh'), str(dist), image, lane['skeleton'], str(evidence), str(definition), str(tools), str(cache)], stdout=log, stderr=subprocess.STDOUT, start_new_session=True)
        try:
            rc = proc.wait(timeout=420)
        except subprocess.TimeoutExpired:
            os.killpg(proc.pid, signal.SIGTERM)
            try:
                proc.wait(timeout=20)
            except subprocess.TimeoutExpired:
                os.killpg(proc.pid, signal.SIGKILL)
                proc.wait()
            rc = 124
    status = 'BLOCKED' if rc == 124 else 'FAIL'
    if rc == 0 and (evidence / 'status.txt').is_file() and (evidence / 'status.txt').read_text().strip() == 'PASS':
        try:
            phases = [json.loads((evidence / (p + '.json')).read_text()) for p in ('active', 'cached')]
            runtime=json.loads((evidence/'runtime-versions.json').read_text())
            lock_digest=hashlib.sha256((evidence/'consumer.lock').read_bytes()).hexdigest()
            adapter_pkg={'headless':None,'livewire':'livewire/livewire','moonshine':'moonshine/moonshine'}[lane['adapter']]
            actual_adapter=runtime.get(adapter_pkg)
            active_controls=phases[0]['controls']
            adapter_controls=lane['adapter']=='headless' or any(c.get('positiveSearchRows')==1 for c in active_controls)
            if lane['adapter']=='moonshine':
                adapter_controls=adapter_controls and any(c.get('createdFilterRows')==1 for c in active_controls) and any(c.get('sameInstanceRevocation') and c.get('cacheFlushAvailable') for c in active_controls)
            elif lane['adapter']=='livewire':
                adapter_controls=adapter_controls and any(c.get('unconsumedLivewireCsrfDenied') and c.get('versionBefore')==4 and c.get('consumedBefore')==0 for c in active_controls)
            if adapter_controls and all(p['finalVersion'] == 5 and p['rollbackTo'] == 1 and p['verifiedLink'] and p['privateUnchanged']
                   and p['legacyPreserved'] and p['newRawClean'] and p['activityCount'] == 4 and p['versionCount'] == 5
                   and p['consumedCount'] == 1 and p['wireLeakCount'] == 0 and p['pageErrors'] == 0
                   and p['consoleLeakCount'] == 0 and p['consoleExceptions'] == 0
                   and any(c.get('guestDenied') for c in p['controls']) and any(c.get('secondAuthenticatedActorDenied') for c in p['controls'])
                   and p['adapter']==lane['adapter'] and p['phase']==phase and p['initialVersion']==initial
                   for p,phase,initial in zip(phases,('active','cached'),(3,5))) \
                    and runtime['php'].startswith(lane['php']+'.') and runtime['framework'].lstrip('v')==lane['framework'] \
                    and (actual_adapter.lstrip('v') if actual_adapter else None)==lane['adapter_version'] \
                    and (runtime['spatie/laravel-activitylog'].lstrip('v') if runtime['spatie/laravel-activitylog'] else None)==lane['spatie_version'] \
                    and runtime['lock_sha256']==lock_digest:
                status = 'PASS'
        except (OSError, ValueError, KeyError, TypeError) as error:
            failed_lane(evidence, rc, 'FAIL', error=error)
    if status != 'PASS':
        failed_lane(evidence, rc, status)
    result = {**lane, 'image': image, 'status': status, 'exit': rc, 'seconds': round(time.monotonic()-start,1)}
    print(status, name, result['seconds'], flush=True)
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('dist', type=Path)
    parser.add_argument('output', type=Path)
    parser.add_argument('tools', type=Path)
    parser.add_argument('--sha', required=True)
    parser.add_argument('--sha256', required=True)
    parser.add_argument('--manifest-sha256')
    parser.add_argument('--jobs', type=int, choices=range(1,5), default=3)
    parser.add_argument('--lane', action='append')
    args=parser.parse_args()
    dist, _ = verify_dist(args.dist,args.sha,args.sha256,args.manifest_sha256)
    tools=args.tools.resolve(strict=True)
    if (tools/'package-lock.json').read_bytes() != (HERE/'package-lock.json').read_bytes():
        raise SystemExit('Pinned browser dependency lock mismatch')
    frozen=json.loads((HERE/'q1c-lanes.json').read_text())
    lane_ids=args.lane or frozen
    if not set(lane_ids)<=set(frozen):
        raise SystemExit('Unknown browser lane')
    lanes=[lane for lane in json.loads((HERE.parent/'q1b-matrix.json').read_text()) if lane['id'] in lane_ids]
    assert len(lanes)==len(lane_ids) and all(not lane['expect_security_block'] and not lane['expect_incompatible'] for lane in lanes)
    output=args.output.resolve()
    output.mkdir(mode=0o700,parents=True,exist_ok=False)
    (output/'definitions').mkdir()
    images={php:subprocess.check_output(['docker','image','inspect','--format','{{.Id}}',IMAGES[php]],text=True).strip() for php in {lane['php'] for lane in lanes}}
    data={'source_sha':args.sha,'dist_sha256':args.sha256,'full_matrix':not args.lane,'manifest_sha256':hashlib.sha256((dist/'manifest.json').read_bytes()).hexdigest(),'expected_lanes':lane_ids,'results':[]}
    with tempfile.TemporaryDirectory(prefix='moontrail-q1c-cache-') as cache, ThreadPoolExecutor(max_workers=args.jobs) as executor:
        work={executor.submit(run_lane,lane,dist,output,Path(cache),images[lane['php']],tools):lane for lane in lanes}
        for job in as_completed(work):
            try:
                result=job.result()
            except Exception as error:
                lane=work[job]
                failed_lane(output/lane['id'],1,'FAIL',phase='runner',error=error)
                result={**lane,'status':'FAIL','exit':1,'error_kind':type(error).__name__}
            data['results'].append(result)
            data['results'].sort(key=lambda row:row['id'])
            tmp=output/'matrix-results.tmp'
            tmp.write_text(json.dumps(data,indent=2)+'\n')
            tmp.replace(output/'matrix-results.json')
    if any(row['status']!='PASS' for row in data['results']):
        raise SystemExit(1)


if __name__=='__main__':
    main()
