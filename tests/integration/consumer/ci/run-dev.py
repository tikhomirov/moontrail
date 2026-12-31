#!/usr/bin/env python3
"""Portable isolated locked source QA and explicit compatibility dev probes."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import uuid

HERE=Path(__file__).resolve().parent
ROOT=HERE.parents[3]
LOCK=json.loads((HERE/'runtime-lock.json').read_text())
from evidence import safe_copy


def run(command,**kwargs):
    subprocess.run(command,check=True,**kwargs)


def cleanup_owned(label,owner):
    # Only an exact invocation-generated owner label authorizes cleanup.
    if not re.fullmatch('[a-z0-9-]{1,100}',owner):
        raise ValueError('Invalid fixture cleanup owner')
    for kind,list_args,inspect_format in [('container',['ps','-aq'],'{{ index .Config.Labels "'+label+'" }}'),('network',['network','ls','-q'],'{{ index .Labels "'+label+'" }}')]:
        found=subprocess.check_output(['docker',*list_args,'--filter',f'label={label}={owner}'],text=True).split()
        for identifier in found:
            probe=subprocess.run(['docker',kind,'inspect','--format',inspect_format,identifier],capture_output=True,text=True)
            if probe.returncode!=0:
                continue
            if probe.stdout.strip()==owner:
                command=['docker','rm','-f',identifier] if kind=='container' else ['docker','network','rm',identifier]
                # --rm may race with inspection; the exact final label inventory is authoritative.
                subprocess.run(command,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        remaining=subprocess.check_output(['docker',*list_args,'--filter',f'label={label}={owner}'],text=True).split()
        if remaining:
            raise RuntimeError('Owned fixture cleanup incomplete')


def fixture_docker(image,network,mounts,command,*,tmp_size='256m',timeout=600):
    owner='moontrail-ci-dev-'+uuid.uuid4().hex
    label='moontrail.ci.dev.fixture'
    try:
        run(['docker','run','--rm','--name',owner,'--label',f'{label}={owner}','--network',network,'--read-only',
             '--tmpfs',f'/tmp:rw,nosuid,nodev,size={tmp_size}','--cap-drop','ALL','--security-opt','no-new-privileges',
             '-u',f'{os.getuid()}:{os.getgid()}',*mounts,'--entrypoint','sh',image,*command],timeout=timeout)
    finally:
        cleanup_owned(label,owner)


def container(image,work,network,*command):
    fixture_docker(image,network,['-v',f'{work}:/work:rw'],['-c',*command])


def lock_hash(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('mode',choices=('quality','source','tests','runtime-contract'))
    parser.add_argument('output',type=Path)
    parser.add_argument('--sha',required=True)
    parser.add_argument('--php',choices=('8.2','8.3','8.4'),default='8.4')
    parser.add_argument('--laravel',default='auto')
    parser.add_argument('--moonshine',default='auto')
    parser.add_argument('--testbench',default='auto')
    parser.add_argument('--brick',default='auto')
    args=parser.parse_args()
    root=ROOT
    git=lambda *a:subprocess.check_output(['git','-C',str(root),*a],text=True).strip()
    if not re.fullmatch('[a-f0-9]{40}',args.sha) or git('rev-parse','HEAD')!=args.sha or git('status','--porcelain'):
        raise ValueError('Development gate requires exact clean checkout')
    if args.mode in ('quality','source') and args.php!='8.4':
        raise ValueError('Locked dev quality/source gate requires PHP8.4')
    image=os.environ['MOONTRAIL_PROBE_IMAGE'] if args.mode=='source' else os.environ[f'MOONTRAIL_PHP{args.php.replace(".","")}_IMAGE']
    out=args.output.resolve();out.mkdir(mode=0o700,parents=True,exist_ok=False)
    result={'mode':args.mode,'source_sha':args.sha,'php':LOCK['php'][args.php]['version'],'image':image,'status':'FAIL','phase':'initialization','exit':1}
    try:
        with tempfile.TemporaryDirectory(prefix='moontrail-ci-dev-') as name:
            work=Path(name)
            result['phase']='dependency-preparation'
            if args.mode=='runtime-contract':
                # This distinct source-only runtime contract retains the original
                # Composer path-package check; no claim it is an immutable dist lane.
                fixture_docker(image,'bridge',['-v',f'{root}:/source:ro'],['/source/tests/integration/run-runtime-consumer-probe.sh',LOCK['php'][args.php]['version'],args.laravel,args.brick],tmp_size='512m')
            else:
                for file in ('composer.json','composer.lock'):
                    shutil.copyfile(root/file,work/file)
                original=lock_hash(root/'composer.lock')
                shutil.copyfile(HERE.parent/'verify-legacy-audit.php',work/'verify-legacy-audit.php')
                # Only Composer metadata and the narrow public-advisory checker are
                # visible during downloads; no host env, credentials or application.
                prep='''set -eu
cd /work
mkdir -m 700 home cache composer-home
composer_run() { env -i PATH="$PATH" HOME=/work/home COMPOSER_HOME=/work/composer-home COMPOSER_CACHE_DIR=/work/cache composer "$@"; }
composer_run validate --strict --no-interaction
if [ "$1" = tests ]; then
    composer_run require "laravel/framework:$2" "orchestra/testbench:$3" "moonshine/moonshine:$4" --no-interaction --no-update
    if [ "${2#11.}" != "$2" ]; then
        composer_run update --no-install --no-scripts --prefer-dist --no-interaction --no-progress --no-blocking
        audit_rc=0; composer_run audit --locked --format=json > /work/audit.json || audit_rc=$?
        php /work/verify-legacy-audit.php /work/audit.json "$audit_rc"
    else
        composer_run update --no-install --no-scripts --prefer-dist --no-interaction --no-progress
        composer_run audit --locked --format=json > /work/audit.json
    fi
fi
composer_run install --no-scripts --prefer-dist --no-interaction --no-progress
composer_run check-platform-reqs
'''
                container(image,work,'bridge',prep,'sh',args.mode,args.laravel,args.testbench,args.moonshine)
                if args.mode in ('quality','source') and lock_hash(work/'composer.lock')!=original:
                    raise ValueError('Locked dev dependency install modified lock')
                # Materialize exact tracked repository after the network phase.
                with tempfile.TemporaryDirectory(prefix='moontrail-ci-tree-') as tree_name:
                    tree=Path(tree_name)
                    run(['git','-C',str(root),'checkout-index','--all',f'--prefix={tree}/'])
                    for entry in tree.iterdir():
                        if entry.name in ('composer.json','composer.lock'):
                            continue
                        if entry.is_symlink():
                            raise ValueError('Unexpected tracked symlink')
                        if entry.is_dir():
                            shutil.copytree(entry,work/entry.name,dirs_exist_ok=True)
                        else:
                            shutil.copy2(entry,work/entry.name)
                result['lock_sha256']=lock_hash(work/'composer.lock')
                safe_copy(work/'composer.lock',out/'dev.lock')
                if args.mode=='source':
                    env={**os.environ,'MOONTRAIL_VENDOR':str(work/'vendor'),'MOONTRAIL_PROBE_IMAGE':image}
                    env.pop('BASELINE_OVERRIDE',None)
                    result['wrappers']={}
                    result['wrapper_cleanup']={}
                    for label,script,extra in [('sqlite','run-version-ledger-probe.sh',['sqlite']),('db','run-version-ledger-db-probes.sh',[]),('cache','run-cache-runtime-probes.sh',[])]:
                        result['phase']='source-'+label
                        owner='moontrail-source-'+uuid.uuid4().hex
                        env['MOONTRAIL_SOURCE_RUN_ID']=owner
                        try:
                            rc=subprocess.run(['timeout','--signal=TERM','--kill-after=20s','360s','sh',str(root/'tests/integration'/script),*extra],env=env).returncode
                            result['wrappers'][label]=rc
                        finally:
                            cleanup_owned('moontrail.source.fixture',owner)
                            result['wrapper_cleanup'][label]=True
                    if any(result['wrappers'].values()):
                        raise ValueError('Source probe wrapper failure')
                else:
                    result['phase']='composer-ci' if args.mode=='quality' else 'source-pest'
                    cmd='''set -eu
cd /work
ln -sfn /work/vendor /work/vendor/orchestra/testbench-core/laravel/vendor
export HOME=/tmp COMPOSER_HOME=/tmp COMPOSER_DISABLE_NETWORK=1
if [ "$1" = quality ]; then composer --no-plugins ci --no-interaction; else composer --no-plugins test --no-interaction; fi
'''
                    container(image,work,'none',cmd,'sh',args.mode)
            result.update(status='PASS',exit=0,phase='complete')
    except subprocess.CalledProcessError as error:
        result['exit']=error.returncode
        raise
    except subprocess.TimeoutExpired:
        result.update(status='BLOCKED',exit=124)
        raise
    finally:
        (out/'result.json').write_text(json.dumps(result,sort_keys=True,indent=2)+'\n')
    print(f'PASS exact portable source {args.mode} gate')


if __name__=='__main__':
    main()
