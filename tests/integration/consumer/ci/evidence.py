#!/usr/bin/env python3
"""Export only bounded allow-listed evidence; assert the complete frozen CI matrix."""
import argparse
import hashlib
import json
from pathlib import Path
import re
from urllib.parse import urlsplit

from browser_identity import valid_chrome_version

HERE = Path(__file__).resolve().parent
FIXTURES = HERE.parent
LOCK = json.loads((HERE/'runtime-lock.json').read_text())
SUITES = ('compatibility', 'browser', 'upgrade', 'roundtrip')
BACKENDS = [(driver, backend) for driver in ('sqlite','mysql','pgsql') for backend in ('database','spatie')]
COMMON = {'failure.json','status.txt','skeleton-metadata.json','audit.json','image-id.txt','lane.json','runtime-versions.json','consumer.lock','dist-manifest.json','manifest.json'}
EXTRA = {
    'compatibility': {'http-uncached.json','http-cached.json','http-native.json','http-none.json','negative-proof.json'},
    'browser': {'active.json','cached.json','chrome-version.txt','node-version.txt','package-lock.json','browser-failure.json'},
    'upgrade': {'backup-sha256.txt','before-prune-manifest.json','candidate-dist-manifest.json','candidate.lock','changed-interrupt.json','db-image.txt','first-new.json','interrupt.json','interrupted-state.json','latest-manifest.json','latest-restore.json','latest-state.json','new-audit.json','normal-first-new.json','normal-old-proof.json','normal-upgrade.json','old-audit.json','old-dist-manifest.json','old-restore.json','old-state.json','old.lock','php-image.txt','stale-manifest.json','stale-restore.json','stale-state.json','upgrade.json'},
    'roundtrip': {'custom-prune.json','invalid-prune.json','atomic-failure.json','cache-probe.passed','db-image.txt','fresh-roundtrip.json','ledger-probe.passed','php-image.txt','redis-app.json','redis-image.txt','retention-restart.json'},
}
MAX_EVIDENCE = 4 * 1024 * 1024
FORBIDDEN = re.compile(rb'Q1[CE]_(?:PRIVATE_|DENIED_|LEGACY_)|Q1D_SYNTHETIC_|APP_KEY=|synthetic-only-password|synthetic-probe-password|synthetic-root-password')


def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def read(path):
    if path.is_symlink() or not path.is_file() or path.stat().st_size > MAX_EVIDENCE:
        raise ValueError('Evidence must be a bounded regular file')
    return json.loads(path.read_text())


def lane_definitions(suite):
    definitions = {d['id']:d for d in read(FIXTURES/'q1b-matrix.json')}
    if suite == 'compatibility':
        return definitions
    if suite == 'browser':
        return {name:definitions[name] for name in read(FIXTURES/'browser/q1c-lanes.json')}
    result = {f'{driver}-{backend}':{'driver':driver,'backend':backend} for driver,backend in BACKENDS}
    if suite == 'roundtrip':
        result['pgsql-spatie-redis'] = {'driver':'pgsql','backend':'spatie','redis':True}
        for name,definition in result.items():
            definition.setdefault('redis',False)
            definition['lane'] = name
    return result


def lane_name(suite,row):
    if suite in ('compatibility','browser'):
        return row['id']
    if suite == 'roundtrip':
        return row['lane']
    return f'{row["driver"]}-{row["backend"]}'


def expected_status(definition):
    return 'SECURITY-BLOCKED' if definition.get('expect_security_block') else ('UPSTREAM-INCOMPATIBLE' if definition.get('expect_incompatible') else 'PASS')


def safe_url_values(value):
    if isinstance(value,dict):
        for key,item in value.items():
            if key.lower() in {'password','app_key','csrf','csrf_token','access_token','api_key','private_key','client_secret','authorization'}:
                raise ValueError('Credential field is not safe evidence')
            if key.lower()=='url' and isinstance(item,str) and (item.startswith('file:') or item.startswith('/')):
                if not re.fullmatch(r'file:///(?:old-)?dist/moontrail-[a-f0-9]{40}\.zip',item):
                    raise ValueError('Non-distribution local URL is not safe evidence')
            if key.lower() == 'url' and isinstance(item,str) and item.startswith(('https://','http://','ssh://','git://')):
                url = urlsplit(item)
                if url.username or url.password or re.search(r'(?:token|password|credential|secret|signature|api[_-]?key)=',url.query,re.I):
                    raise ValueError('Credential-bearing URL is not safe evidence')
            safe_url_values(item)
    elif isinstance(value,list):
        for item in value:
            safe_url_values(item)


def safe_copy(src,dest):
    if src.is_symlink() or not src.is_file() or src.stat().st_size > MAX_EVIDENCE:
        raise ValueError('Evidence must be a bounded regular file')
    data = src.read_bytes()
    if FORBIDDEN.search(data):
        raise ValueError('Protected fixture canary in artifact evidence')
    if src.suffix in ('.json','.lock'):
        parsed=json.loads(data)
        safe_url_values(parsed)
        if src.name in ('failure.json','browser-failure.json'):
            allowed={'phase','exit','status','error_kind','server_error_count'} if src.name=='failure.json' else {'phase','checkpoint','kind','code','message_sha256'}
            if not isinstance(parsed,dict) or not set(parsed)<=allowed:
                raise ValueError('Unexpected diagnostic fields')
            for key, value in parsed.items():
                if key in ('exit','server_error_count'):
                    if type(value) is not int or not 0<=value<=1000000: raise ValueError('Invalid diagnostic number')
                elif key=='message_sha256':
                    if not re.fullmatch('[a-f0-9]{64}',value): raise ValueError('Invalid diagnostic digest')
                elif value is not None and (not isinstance(value,str) or not re.fullmatch('[A-Za-z0-9_-]{1,100}',value)):
                    raise ValueError('Invalid diagnostic marker')
    dest.write_bytes(data)


def negative_proof(source,definition,status):
    log = source/'solver.log'
    if not log.is_file() or log.stat().st_size > MAX_EVIDENCE:
        raise ValueError('Missing bounded original solver evidence')
    text = log.read_text(errors='replace')
    if status == 'UPSTREAM-INCOMPATIBLE':
        if definition.get('expect_incompatible')!='php13' or not re.search(r'laravel/framework.*requires? php \^8\.3.*does not satisfy',text):
            raise ValueError('Upstream incompatibility is not proven')
        return {'status':status,'reason':'laravel13-requires-php83'}
    advisory=definition.get('expect_security_block')
    if not advisory:
        raise ValueError('Unexpected security exclusion')
    audit = source/'audit.json'
    if definition['framework'].startswith('11.'):
        data=read(audit)
        if advisory not in [r['advisoryId'] for r in data['advisories']['moonshine/moonshine']]:
            raise ValueError('Missing exact unrelated MoonShine audit advisory')
    elif advisory not in text or not re.search(r'moonshine/moonshine 4\.8\.0.*affected by security advisories',text):
        raise ValueError('Missing exact modern security-blocked solver diagnostic')
    return {'status':status,'package':'moonshine/moonshine','version':'4.8.0','advisory':advisory}


def export(suite,raw,out,pins,runtime=None,browser_runtime=None):
    out.mkdir(mode=0o700,parents=True,exist_ok=False)
    definitions=lane_definitions(suite)
    matrix_path=raw/'matrix-results.json'
    if matrix_path.is_file():
        data=read(matrix_path)
        safe_copy(matrix_path,out/'matrix-results.json')
    else:
        data={'source_sha':pins['sha'],'dist_sha256':pins['sha256'],'manifest_sha256':pins['manifest_sha256'],'full_matrix':False,'results':[]}
        (out/'matrix-results.json').write_text(json.dumps(data,indent=2)+'\n')
        (out/'failure.json').write_text('{"phase":"matrix-not-started-or-interrupted","exit":1}\n')
    if runtime is not None and runtime.is_file():
        safe_copy(runtime,out/'runtime-images.json')
    if browser_runtime is not None and browser_runtime.is_file():
        safe_copy(browser_runtime,out/'browser-runtime.json')
    for row in data['results']:
        name=lane_name(suite,row)
        if name not in definitions:
            raise ValueError('Unknown lane evidence name')
        source=raw/name
        dest=out/name
        dest.mkdir(mode=0o700)
        if not source.is_dir() or source.is_symlink():
            (dest/'failure.json').write_text('{"phase":"missing-lane-evidence","exit":1}\n')
            continue
        for filename in sorted(COMMON|EXTRA[suite]):
            origin=source/filename
            if origin.is_file():
                safe_copy(origin,dest/filename)
        if suite=='browser' and (source/(name+'.json')).is_file():
            safe_copy(source/(name+'.json'),dest/'lane.json')
        if row.get('status') in ('SECURITY-BLOCKED','UPSTREAM-INCOMPATIBLE'):
            (dest/'negative-proof.json').write_text(json.dumps(negative_proof(source,definitions[name],row['status']),sort_keys=True)+'\n')
    print(f'PASS bounded allow-listed {suite} evidence export')


def require(condition,message):
    if not condition:
        raise ValueError(message)


def lock_identity(path,metadata):
    lock=read(path)
    packages=[p for p in lock['packages'] if p['name']=='tikhomirov/moontrail']
    require(len(packages)==1 and not lock.get('packages-dev'),'Expected immutable no-dev lock')
    record=packages[0]
    prefix='old-dist' if metadata['source_sha']=='74633bfa87523cf4b8b851ac22012f9ffea7377a' else 'dist'
    require(record.get('version')==('1.3.2' if prefix=='old-dist' else '1.4.0-RC1'),'Distribution package version mismatch')
    require(record.get('dist')=={'type':'zip','url':f'file:///{prefix}/{metadata["archive"]}','reference':metadata['source_sha'],'shasum':metadata['dist_sha1']} and 'source' not in record,'Consumer exact distribution lock mismatch')
    return sha(path)


def check_manifest(path,pins,legacy=False):
    prefix='old_' if legacy else ''
    require(sha(path)==pins[prefix+'manifest_sha256'],'Evidence manifest differs from trusted build output')
    data=read(path)
    require(data['source_sha']==pins[prefix+'sha'] and data['dist_sha256']==pins[prefix+'sha256'],'Evidence manifest pins mismatch')
    return data


def validate_matrix(suite,data,pins):
    definitions=lane_definitions(suite)
    require(data.get('source_sha')==pins['sha'] and data.get('dist_sha256')==pins['sha256'] and data.get('manifest_sha256')==pins['manifest_sha256'] and data.get('full_matrix') is True,'Incomplete or stale matrix identity')
    if suite=='upgrade':
        require(data.get('old_sha')==pins['old_sha'] and data.get('old_hash')==pins['old_sha256'] and data.get('old_manifest_sha256')==pins['old_manifest_sha256'],'Historical matrix pins mismatch')
    rows=data['results']
    names=[lane_name(suite,row) for row in rows]
    require(len(names)==len(definitions) and len(set(names))==len(names) and set(names)==set(definitions),'Missing, unexpected or duplicated required lanes')
    for row,name in zip(rows,names):
        definition=definitions[name]
        require(all(row.get(k)==v for k,v in definition.items()) and row.get('status')==expected_status(definition) and row.get('exit')==0,'Required lane condition not verified: '+name)
    return dict(zip(names,rows))


def locked_version(path,package):
    packages=[p for p in read(path)['packages'] if p['name']==package]
    require(len(packages)<=1,'Duplicate package lock entry')
    return packages[0]['version'].lstrip('v') if packages else None


def verify_runtime_images(runtime_set):
    require(runtime_set['platform']==LOCK['platform'],'Physical runtime platform mismatch')
    images=runtime_set['images']
    for key,info in images.items():
        require(bool(re.fullmatch('sha256:[a-f0-9]{64}',info['id'])),'Physical image digest malformed')
        if key in ('mysql','pgsql','redis'):
            require(info['base']==LOCK[key]['image'] and info['expected_version']==LOCK[key]['version'],'Physical service image pin mismatch')
        elif key in ('php-8.2','php-8.3','php-8.4'):
            php=key.removeprefix('php-')
            rt=info['runtime']
            require(info['base']==LOCK['php'][php]['image'] and info['composer_base']==LOCK['composer']['image'] and rt['php']==LOCK['php'][php]['version'] and rt['composer']==LOCK['composer']['version'] and rt['bcmath'] is True and rt['pdo']==['sqlite'],'Physical PHP base runtime pin mismatch')
    for key,parent,php,redis in [('php-db','php-8.3','8.3',False),('php-db-redis','php-db','8.3',True),('php-source','php-8.4','8.4',True)]:
        if key not in images:
            continue
        info=images[key]; rt=info['runtime']
        require(info['base']==images[parent]['id'] and rt['php']==LOCK['php'][php]['version'] and rt['composer']==LOCK['composer']['version'] and rt['bcmath'] is True and set(rt['pdo'])=={'sqlite','mysql','pgsql'} and rt['redis']==(LOCK['redis']['php_extension'] if redis else False),'Derived physical image parent/runtime mismatch: '+key)
    return images


def verify_lane_image(suite,lane,row,images,definition):
    if suite in ('compatibility','browser'):
        require(read(lane/'lane.json')==definition,'Actual frozen lane definition mismatch')
        expected=images[f'php-{definition["php"]}']['id']
        recorded=row['image_id'] if suite=='compatibility' else row['image']
        actual=(lane/'image-id.txt').read_text().strip()
        require(actual==expected and recorded==expected,'Physical image identity mismatch, including solver-only lane')
    else:
        expected=images['php-db' if suite=='upgrade' else 'php-db-redis']['id']
        actual=(lane/'php-image.txt').read_text().strip()
        require(actual==expected,'Physical database consumer PHP image mismatch')


def verify_db_framework(lane,row,runtime,*,upgrade=False):
    framework='12.78.0' if row['backend']=='database' else '13.50.0'
    spatie=None if row['backend']=='database' else '4.12.3'
    actual_definition=read(lane/'lane.json')
    expected_id=f"q1{'d' if upgrade else 'e'}-{row['driver']}-{row['backend']}"
    require(actual_definition['id']==expected_id and actual_definition['php']=='8.3' and actual_definition['framework']==framework and actual_definition['adapter']=='headless' and actual_definition['adapter_version'] is None and actual_definition['spatie_version']==spatie,'Actual DB consumer lane definition mismatch')
    actual=runtime.get('spatie')
    require(runtime['laravel'].lstrip('v')==framework and (actual.lstrip('v') if actual else None)==spatie and row['runtime']==runtime,'Actual DB consumer Laravel/Spatie runtime mismatch')
    locks=[lane/'old.lock',lane/'candidate.lock'] if upgrade else [lane/'consumer.lock']
    for path in locks:
        require(locked_version(path,'laravel/framework')==framework and locked_version(path,'spatie/laravel-activitylog')==spatie,'Actual DB consumer Laravel/Spatie lock mismatch')
        require(locked_version(path,'moonshine/moonshine') is None and locked_version(path,'livewire/livewire') is None,'Headless DB consumer optional adapter mismatch')


def verify_browser_runtime(lane,browser):
    expected,frozen_node=LOCK['chrome'],LOCK['node']
    npm_sha=sha(FIXTURES/'browser/package-lock.json')
    require(browser['chrome_sha256']==expected['sha256'] and valid_chrome_version(browser['chrome'],expected['version']) and browser['node']==frozen_node and browser['npm_lock_sha256']==npm_sha,'Browser frozen preparation identity mismatch')
    require(valid_chrome_version((lane/'chrome-version.txt').read_text(),expected['version']) and (lane/'node-version.txt').read_text().strip()=='v'+frozen_node and sha(lane/'package-lock.json')==npm_sha,'Browser actual lane runtime/tool lock mismatch')


def aggregate(suite,path,pins):
    rows=validate_matrix(suite,read(path/'matrix-results.json'),pins)
    definitions=lane_definitions(suite)
    images=verify_runtime_images(read(path/'runtime-images.json'))
    for name,row in rows.items():
        lane=path/name
        status=row['status']
        require((lane/'status.txt').read_text().strip()==status,'Lane marker mismatch: '+name)
        verify_lane_image(suite,lane,row,images,definitions[name])
        if status!='PASS':
            proof=read(lane/'negative-proof.json')
            require(proof['status']==status,'Negative proof mismatch')
            if status=='SECURITY-BLOCKED':
                require(proof['advisory']==definitions[name]['expect_security_block'] and proof['version']=='4.8.0','Security exclusion proof mismatch')
            else:
                require(proof['reason']=='laravel13-requires-php83','Upstream proof mismatch')
            check_manifest(lane/'dist-manifest.json',pins)
            continue
        if suite=='upgrade':
            current=check_manifest(lane/'candidate-dist-manifest.json',pins)
            legacy=check_manifest(lane/'old-dist-manifest.json',pins,legacy=True)
            require(lock_identity(lane/'old.lock',legacy)==read(lane/'old-state.json')['lock_sha256'],'Historical lock mismatch')
            require(lock_identity(lane/'candidate.lock',current)==read(lane/'latest-state.json')['lock_sha256'],'Upgrade final lock mismatch')
            require(read(lane/'normal-upgrade.json')['ordinary_uninterrupted'] and read(lane/'latest-restore.json')['retired_correlation_denied'],'Upgrade proof missing')
            runtime=read(lane/'old-state.json')['runtime']; verify_db_framework(lane,row,runtime,upgrade=True)
        else:
            current=check_manifest(lane/('dist-manifest.json' if suite=='compatibility' else 'manifest.json'),pins)
            runtime=read(lane/'retention-restart.json')['runtime'] if suite=='roundtrip' else read(lane/'runtime-versions.json')
            require(lock_identity(lane/'consumer.lock',current)==runtime['lock_sha256'],'Consumer final lock mismatch')
            if suite=='roundtrip':
                require(read(lane/'fresh-roundtrip.json')['protected_unchanged'] and read(lane/'atomic-failure.json')['save_veto_unchanged'] and read(lane/'retention-restart.json')['retired_claim'],'Roundtrip proof missing')
                require(read(lane/'invalid-prune.json')=={'invalid_cases':10,'owned_unchanged':True,'portable_cutoff_accepted':True},'Actual invalid prune proof missing')
                require(read(lane/'custom-prune.json')=={'soft_deleted':True,'exact_scope_preserved':True,'repeated_unchanged':True,'unscoped_alternate_pruned':True,'owned_unchanged':True},'Actual custom prune proof missing')
                if row['redis']:
                    require((lane/'cache-probe.passed').read_text()=='PASS' and read(lane/'redis-app.json')['computations']==1 and read(lane/'redis-app.json')['redis']==LOCK['redis']['version'] and read(lane/'redis-app.json')['phpredis']==LOCK['redis']['php_extension'] and (lane/'redis-image.txt').read_text().strip()==images['redis']['id'],'Redis proof/runtime image missing')
                elif row['backend']=='spatie':
                    require((lane/'ledger-probe.passed').read_text()=='PASS','Physical ledger proof missing')
                verify_db_framework(lane,row,runtime)
            else:
                definition=definitions[name]
                require(runtime['framework'].lstrip('v')==definition['framework'],'Framework lane differs')
                require(runtime['php']==LOCK['php'][definition['php']]['version'],'Exact PHP lane differs')
                for pkg,expected in [('livewire/livewire',definition['adapter_version'] if definition['adapter']=='livewire' else None),('moonshine/moonshine',definition['adapter_version'] if definition['adapter']=='moonshine' else None),('spatie/laravel-activitylog',definition['spatie_version'])]:
                    actual=runtime.get(pkg)
                    require((actual.lstrip('v') if actual else None)==expected and locked_version(lane/'consumer.lock',pkg)==expected,'Optional package lane or lock differs')
                require(locked_version(lane/'consumer.lock','laravel/framework')==definition['framework'],'Framework lock differs')
                if suite=='browser':
                    browser=read(path/'browser-runtime.json')
                    verify_browser_runtime(lane,browser)
                    require(all(read(lane/f'{phase}.json')['finalVersion']==5 for phase in ('active','cached')),'Browser phases missing')
                else:
                    require(all(read(lane/f'http-{phase}.json')['version']==2 for phase in ('uncached','cached')),'Actual consumer HTTP evidence missing')
        if suite in ('upgrade','roundtrip'):
            require(runtime['php']==LOCK['php']['8.3']['version'],'Exact physical PHP8.3 differs')
            require(runtime['database']==('3.40.1' if row['driver']=='sqlite' else LOCK[row['driver']]['version']),'Physical DB version mismatch')
            expected_db_image='none' if row['driver']=='sqlite' else images[row['driver']]['id']
            require((lane/'db-image.txt').read_text().strip()==expected_db_image,'Physical DB image mismatch')
    return {status:sum(r['status']==status for r in rows.values()) for status in ('PASS','SECURITY-BLOCKED','UPSTREAM-INCOMPATIBLE')}


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action',choices=('export','aggregate'))
    parser.add_argument('path',type=Path)
    parser.add_argument('--suite',choices=SUITES)
    parser.add_argument('--output',type=Path)
    parser.add_argument('--runtime',type=Path)
    parser.add_argument('--browser-runtime',type=Path)
    for name in ('sha','sha256','manifest-sha256','old-sha','old-sha256','old-manifest-sha256'):
        parser.add_argument('--'+name,required=True)
    args=parser.parse_args()
    pins={name:getattr(args,name) for name in ('sha','sha256','manifest_sha256','old_sha','old_sha256','old_manifest_sha256')}
    if args.action=='export':
        if args.suite is None or args.output is None:
            parser.error('export requires suite and output')
        export(args.suite,args.path,args.output,pins,args.runtime,args.browser_runtime)
    else:
        report={suite:aggregate(suite,args.path/suite,pins) for suite in SUITES}
        print(json.dumps(report,indent=2,sort_keys=True))
        if args.output is not None:
            args.output.write_text(json.dumps({'pins':pins,'results':report},indent=2,sort_keys=True)+'\n')


if __name__=='__main__':
    main()
