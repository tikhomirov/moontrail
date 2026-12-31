#!/usr/bin/env python3
"""Actual published 1.3.2 → exact candidate on six physical database/backend lanes."""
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
from artifact_gate import verify_dist, LEGACY_LOCAL_ARCHIVE_SHA256
from matrix_evidence import failed_lane

HERE = Path(__file__).resolve().parent
OLD_SHA = '74633bfa87523cf4b8b851ac22012f9ffea7377a'
OLD_HASH = LEGACY_LOCAL_ARCHIVE_SHA256
LANES = [(driver, backend) for driver in ('sqlite', 'mysql', 'pgsql') for backend in ('database', 'spatie')]


def run_lane(driver, backend, old, dist, output):
    name=f'{driver}-{backend}'
    start=time.monotonic()
    evidence=output/name
    print('RUN',name,flush=True)
    with (output/(name+'.log')).open('w') as log:
        proc=subprocess.Popen(['sh',str(HERE/'run-lane.sh'),str(old),str(dist),driver,backend,str(evidence)],stdout=log,stderr=subprocess.STDOUT,start_new_session=True)
        try:
            rc=proc.wait(timeout=480)
        except subprocess.TimeoutExpired:
            os.killpg(proc.pid,signal.SIGTERM)
            try:
                proc.wait(timeout=20)
            except subprocess.TimeoutExpired:
                os.killpg(proc.pid,signal.SIGKILL)
                proc.wait()
            rc=124
    result={'driver':driver,'backend':backend,'status':'BLOCKED' if rc==124 else 'FAIL','exit':rc,'seconds':round(time.monotonic()-start,1)}
    if rc==0 and (evidence/'status.txt').is_file() and (evidence/'status.txt').read_text().strip()=='PASS':
        try:
            read=lambda filename:json.loads((evidence/(filename+'.json')).read_text())
            old_state=read('old-state');upgrade=read('upgrade');normal=read('normal-upgrade');normal_first=read('normal-first-new');prev=read('old-restore');stale=read('stale-restore');latest=read('latest-restore');interrupted=read('interrupt');changed=read('changed-interrupt')
            lock_hash=lambda name:hashlib.sha256((evidence/name).read_bytes()).hexdigest()
            if all([normal['ordinary_uninterrupted'],normal['old_rows_preserved'],normal['old_host_preserved'],normal['old_migrations_preserved'],normal['migration_order']==upgrade['migration_order'],normal_first['version']==5,normal_first['verified'],normal_first['raw_clean'],read('normal-old-proof')['verified'],upgrade['old_rows_preserved'],upgrade['old_host_preserved'],upgrade['old_migrations_preserved'],upgrade['legacy_high_water']==4,upgrade['unattested_quarantined'],upgrade['legacy_rollback_denied'],upgrade['legacy_diff_clean'],upgrade['resumed'],prev['restored_version']==5,stale['denied'],latest['verified'],latest['epoch_rotated'],latest['old_confirmation_denied'],latest['retired_correlation_denied'],latest['restored_version']==8,latest['new_subject_id']==2,latest['new_subject_version']==1,interrupted['prepared'],interrupted['writer_denied'],changed['denied'],not changed['ready'],old_state['lock_sha256']==lock_hash('old.lock'),read('latest-state')['lock_sha256']==lock_hash('candidate.lock'),len((evidence/'backup-sha256.txt').read_text().splitlines())==4]):
                result['status']='PASS'
                result['runtime']=old_state['runtime']
        except (OSError, ValueError, KeyError, TypeError) as error:
            failed_lane(evidence, rc, 'FAIL', error=error)
    if result['status'] != 'PASS':
        failed_lane(evidence, rc, result['status'])
    print(result['status'],name,result['seconds'],flush=True)
    return result


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('old',type=Path);parser.add_argument('dist',type=Path);parser.add_argument('output',type=Path)
    parser.add_argument('--sha',required=True);parser.add_argument('--sha256',required=True);parser.add_argument('--manifest-sha256')
    parser.add_argument('--lane',action='append');parser.add_argument('--old-sha256',default=OLD_HASH);parser.add_argument('--old-manifest-sha256')
    args=parser.parse_args()
    old,_=verify_dist(args.old,OLD_SHA,args.old_sha256,args.old_manifest_sha256,legacy=True);dist,_=verify_dist(args.dist,args.sha,args.sha256,args.manifest_sha256)
    lanes=[lane for lane in LANES if not args.lane or '-'.join(lane) in args.lane]
    if not lanes or (args.lane and len(lanes)!=len(args.lane)):
        raise SystemExit('Unknown frozen lane')
    out=args.output.resolve();out.mkdir(mode=0o700,parents=True,exist_ok=False)
    data={'old_sha':OLD_SHA,'old_hash':args.old_sha256,'source_sha':args.sha,'dist_sha256':args.sha256,'full_matrix':not args.lane,'manifest_sha256':hashlib.sha256((dist/'manifest.json').read_bytes()).hexdigest(),'old_manifest_sha256':hashlib.sha256((old/'manifest.json').read_bytes()).hexdigest(),'results':[]}
    for driver,backend in lanes:  # Sequential to limit concurrent DB memory.
        data['results'].append(run_lane(driver,backend,old,dist,out))
        temp=out/'matrix-results.tmp'
        temp.write_text(json.dumps(data,indent=2)+'\n');temp.replace(out/'matrix-results.json')
    if any(row['status']!='PASS' for row in data['results']):
        raise SystemExit(1)


if __name__=='__main__':
    main()
