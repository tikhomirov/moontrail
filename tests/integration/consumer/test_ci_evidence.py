import json
import importlib.util
from unittest.mock import patch
from pathlib import Path
import sys
import tempfile
import unittest

sys.path.insert(0,str(Path(__file__).resolve().parent/'ci'))
from browser_identity import valid_chrome_version
from evidence import export, expected_status, lane_definitions, safe_copy, validate_matrix, verify_runtime_images, verify_lane_image, verify_db_framework, verify_browser_runtime, LOCK, FIXTURES, sha

PINS={'sha':'a'*40,'sha256':'b'*64,'manifest_sha256':'c'*64,'old_sha':'d'*40,'old_sha256':'e'*64,'old_manifest_sha256':'f'*64}


def matrix(suite):
    data={'source_sha':PINS['sha'],'dist_sha256':PINS['sha256'],'manifest_sha256':PINS['manifest_sha256'],'full_matrix':True,'results':[]}
    if suite=='upgrade':
        data.update(old_sha=PINS['old_sha'],old_hash=PINS['old_sha256'],old_manifest_sha256=PINS['old_manifest_sha256'])
    for name,lane in lane_definitions(suite).items():
        data['results'].append({**lane,'status':expected_status(lane),'exit':0})
    return data


class MatrixCompletenessTest(unittest.TestCase):
    def test_exact_frozen_counts(self):
        for suite,count in [('compatibility',42),('browser',18),('upgrade',6),('roundtrip',7)]:
            self.assertEqual(len(validate_matrix(suite,matrix(suite),PINS)),count)

    def test_absent_lane_and_duplicate_lane_rejected(self):
        for suite in ('compatibility','browser','upgrade','roundtrip'):
            data=matrix(suite)
            data['results'].pop()
            with self.assertRaisesRegex(ValueError,'Missing, unexpected or duplicated'):
                validate_matrix(suite,data,PINS)
            data['results'].append(data['results'][0])
            with self.assertRaisesRegex(ValueError,'Missing, unexpected or duplicated'):
                validate_matrix(suite,data,PINS)

    def test_stale_and_partial_matrix_rejected(self):
        data=matrix('browser'); data['manifest_sha256']='0'*64
        with self.assertRaises(ValueError):
            validate_matrix('browser',data,PINS)
        data=matrix('browser'); data['full_matrix']=False
        with self.assertRaises(ValueError):
            validate_matrix('browser',data,PINS)

    def test_expected_security_and_upstream_are_not_pass(self):
        for status in ('SECURITY-BLOCKED','UPSTREAM-INCOMPATIBLE'):
            data=matrix('compatibility')
            next(row for row in data['results'] if row['status']==status)['status']='PASS'
            with self.assertRaisesRegex(ValueError,'Required lane condition'):
                validate_matrix('compatibility',data,PINS)

    def test_zero_exit_with_wrong_status_rejected(self):
        data=matrix('roundtrip'); data['results'][0]['status']='FAIL'
        with self.assertRaises(ValueError):
            validate_matrix('roundtrip',data,PINS)

    def test_export_never_copies_raw_logs_or_credentials(self):
        with tempfile.TemporaryDirectory() as work:
            root=Path(work); raw=root/'raw'; raw.mkdir(); out=root/'out'
            data=matrix('browser'); data['full_matrix']=False; data['results']=data['results'][:1]
            (raw/'matrix-results.json').write_text(json.dumps(data))
            lane=raw/data['results'][0]['id']; lane.mkdir()
            (lane/'failure.json').write_text('{"phase":"browser-active","exit":1}')
            (lane/'server.log').write_text('sensitive raw data')
            (lane/'.env').write_text('APP_KEY=sensitive data')
            (lane/'synthetic-narrow.png').write_bytes(b'not exported')
            export('browser',raw,out,PINS)
            actual={p.name for p in (out/lane.name).iterdir()}
            self.assertEqual(actual,{'failure.json'})

    def test_sanitized_failure_only_and_no_credential_url(self):
        with tempfile.TemporaryDirectory() as work:
            root=Path(work); target=root/'out'
            for name,value in [('failure.json',{'phase':'active','exit':1,'raw':'do not share'}),('consumer.lock',{'dist':{'url':'https://user:pass@example.test/private'}}),('active.json',{'field':'Q1C_PRIVATE_Secret'}),('old-state.json',{'field':'Q1D_SYNTHETIC_UNATTESTED_PRIVATE'}),('latest-state.json',{'field':'Q1D_SYNTHETIC_FRESH_PRIVATE'}),('consumer.lock',{'dist':{'url':'file:///home/private/source.zip'}}),('active.json',{'APP_KEY':'base64:unknown'})]:
                p=root/name; p.write_text(json.dumps(value))
                with self.assertRaises(ValueError):
                    safe_copy(p,target)
            self.assertFalse(target.exists())

    def test_failed_setup_preserves_incomplete_summary(self):
        with tempfile.TemporaryDirectory() as work:
            root=Path(work); out=root/'out'
            export('upgrade',root/'nonexistent',out,PINS)
            self.assertFalse(json.loads((out/'matrix-results.json').read_text())['full_matrix'])
            self.assertTrue((out/'failure.json').is_file())


class PhysicalIdentityNegativeTest(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.lane=Path(self.temp.name)

    def write(self,name,value):
        (self.lane/name).write_text(json.dumps(value))

    def base_images(self):
        result={}
        for php in ('8.2','8.3','8.4'):
            result['php-'+php]={'id':'sha256:'+php[-1]*64,'base':LOCK['php'][php]['image'],'composer_base':LOCK['composer']['image'],'runtime':{'php':LOCK['php'][php]['version'],'composer':LOCK['composer']['version'],'bcmath':True,'pdo':['sqlite'],'redis':False}}
        result['php-db']={'id':'sha256:'+'5'*64,'base':result['php-8.3']['id'],'runtime':{'php':LOCK['php']['8.3']['version'],'composer':LOCK['composer']['version'],'bcmath':True,'pdo':['sqlite','mysql','pgsql'],'redis':False}}
        result['php-db-redis']={'id':'sha256:'+'6'*64,'base':result['php-db']['id'],'runtime':{'php':LOCK['php']['8.3']['version'],'composer':LOCK['composer']['version'],'bcmath':True,'pdo':['sqlite','mysql','pgsql'],'redis':LOCK['redis']['php_extension']}}
        return result

    def test_negative_solver_row_image_must_match_frozen_physical_image(self):
        image_set=self.base_images()
        name='l13-php82-incompatible'; definition=lane_definitions('compatibility')[name]
        row={**definition,'status':'UPSTREAM-INCOMPATIBLE','exit':0,'image_id':image_set['php-8.2']['id']}
        self.write('lane.json',definition)
        (self.lane/'image-id.txt').write_text(row['image_id'])
        verify_lane_image('compatibility',self.lane,row,image_set,definition)
        (self.lane/'image-id.txt').write_text(image_set['php-8.3']['id'])
        with self.assertRaisesRegex(ValueError,'solver-only'):
            verify_lane_image('compatibility',self.lane,row,image_set,definition)

    def test_derived_database_image_parent_and_physical_extension_are_required(self):
        images=self.base_images(); verify_runtime_images({'platform':LOCK['platform'],'images':images})
        images['php-db-redis']['base']=images['php-8.4']['id']
        with self.assertRaisesRegex(ValueError,'Derived physical image'):
            verify_runtime_images({'platform':LOCK['platform'],'images':images})
        images=self.base_images(); images['php-db-redis']['runtime']['redis']='5.0.0'
        with self.assertRaisesRegex(ValueError,'Derived physical image'):
            verify_runtime_images({'platform':LOCK['platform'],'images':images})

    def test_actual_framework_and_spatie_match_both_upgrade_locks_and_runtime(self):
        runtime={'php':'8.3.38','laravel':'v13.50.0','database':'8.0.46','spatie':'4.12.3'}
        row={'driver':'mysql','backend':'spatie','runtime':runtime.copy()}
        self.write('lane.json',{'id':'q1d-mysql-spatie','php':'8.3','framework':'13.50.0','adapter':'headless','adapter_version':None,'spatie_version':'4.12.3'})
        packages={'packages':[{'name':'laravel/framework','version':'v13.50.0'},{'name':'spatie/laravel-activitylog','version':'4.12.3'}]}
        self.write('old.lock',packages); self.write('candidate.lock',packages)
        verify_db_framework(self.lane,row,runtime,upgrade=True)
        forged=runtime.copy(); forged['laravel']='v12.78.0'
        with self.assertRaisesRegex(ValueError,'runtime mismatch'):
            verify_db_framework(self.lane,row,forged,upgrade=True)
        packages['packages'][1]['version']='4.7.0'; self.write('candidate.lock',packages)
        with self.assertRaisesRegex(ValueError,'lock mismatch'):
            verify_db_framework(self.lane,row,runtime,upgrade=True)

    def test_browser_actual_node_file_must_match_frozen_preparation(self):
        chrome=f'Google Chrome for Testing {LOCK["chrome"]["version"]} stable'
        (self.lane/'chrome-version.txt').write_text(chrome)
        (self.lane/'node-version.txt').write_text('v'+LOCK['node'])
        (self.lane/'package-lock.json').write_bytes((FIXTURES/'browser/package-lock.json').read_bytes())
        browser={'node':LOCK['node'],'chrome':chrome,'chrome_sha256':LOCK['chrome']['sha256'],'npm_lock_sha256':sha(FIXTURES/'browser/package-lock.json')}
        verify_browser_runtime(self.lane,browser)
        (self.lane/'node-version.txt').write_text('v20.0.0')
        with self.assertRaisesRegex(ValueError,'actual lane runtime'):
            verify_browser_runtime(self.lane,browser)

    def test_browser_version_accepts_actual_default_and_stable_label(self):
        version=LOCK['chrome']['version']
        bare=f'Google Chrome for Testing {version}'
        stable=bare+' stable'
        (self.lane/'node-version.txt').write_text('v'+LOCK['node']+'\n')
        (self.lane/'package-lock.json').write_bytes((FIXTURES/'browser/package-lock.json').read_bytes())
        browser={'node':LOCK['node'],'chrome_sha256':LOCK['chrome']['sha256'],'npm_lock_sha256':sha(FIXTURES/'browser/package-lock.json')}
        for valid in (bare,bare+' ',bare+' \n',stable,stable+'\n',stable+'\r\n'):
            self.assertTrue(valid_chrome_version(valid,version),valid)
        for prepared in (bare,stable):
            for actual in (bare+' \n',stable+'\n'):
                with self.subTest(prepared=prepared,actual=actual):
                    browser['chrome']=prepared
                    (self.lane/'chrome-version.txt').write_text(actual)
                    verify_browser_runtime(self.lane,browser)

    def test_browser_version_rejects_foreign_channel_brand_and_version(self):
        version=LOCK['chrome']['version']
        valid=f'Google Chrome for Testing {version} stable'
        invalid=(
            f'Google Chrome for Testing {version} beta',
            f'Google Chrome for Testing {version} dev',
            f'Google Chrome {version} stable',
            f'Chromium {version}',
            f'Google Chrome for Testing {version}.0',
            f'Google Chrome for Testing {version.rsplit(".",1)[0]}',
            f'Google Chrome for Testing {version.rsplit(".",1)[0]}.999 stable',
            valid+' unexpected',
            valid+'\n'+valid,
            f'Google Chrome for Testing  {version}',
            ' '+valid,
            valid+'\n\n',
            valid+' stable',
        )
        (self.lane/'node-version.txt').write_text('v'+LOCK['node'])
        (self.lane/'package-lock.json').write_bytes((FIXTURES/'browser/package-lock.json').read_bytes())
        browser={'node':LOCK['node'],'chrome':valid,'chrome_sha256':LOCK['chrome']['sha256'],'npm_lock_sha256':sha(FIXTURES/'browser/package-lock.json')}
        for actual in invalid:
            with self.subTest(actual=actual):
                self.assertFalse(valid_chrome_version(actual,version))
                (self.lane/'chrome-version.txt').write_text(actual)
                with self.assertRaisesRegex(ValueError,'actual lane runtime'):
                    verify_browser_runtime(self.lane,browser)
                (self.lane/'chrome-version.txt').write_text(valid)
                with self.assertRaisesRegex(ValueError,'frozen preparation'):
                    verify_browser_runtime(self.lane,{**browser,'chrome':actual})


class ScopedCleanupTest(unittest.TestCase):
    def test_refuse_removal_when_inspected_label_does_not_match(self):
        path=Path(__file__).resolve().parent/'ci/run-dev.py'
        spec=importlib.util.spec_from_file_location('ci_run_dev',path)
        mod=importlib.util.module_from_spec(spec); spec.loader.exec_module(mod)
        with patch.object(mod.subprocess,'check_output',side_effect=['unrelated-id','unrelated-id']), patch.object(mod.subprocess,'run') as command:
            command.return_value.returncode=0
            command.return_value.stdout='other-owner\n'
            with self.assertRaisesRegex(RuntimeError,'cleanup incomplete'):
                mod.cleanup_owned('moontrail.ci.dev.fixture','test-owner')
            self.assertEqual(command.call_count,1)
            self.assertIn('inspect',command.call_args.args[0])
            self.assertNotIn('rm',command.call_args.args[0])


if __name__=='__main__':
    unittest.main()
