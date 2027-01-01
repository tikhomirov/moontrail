import hashlib
import json
from pathlib import Path
import shutil
import stat
import subprocess
import tempfile
import unittest
import zipfile

from artifact_gate import LEGACY, sha256, verify_dist

HERE = Path(__file__).resolve().parent


class ExternalArtifactGateTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.workspace = tempfile.TemporaryDirectory()
        cls.root = Path(cls.workspace.name)
        cls.sha = subprocess.check_output(['git', 'rev-parse', 'HEAD'], text=True).strip()
        for name, commit, extra in [('candidate', cls.sha, []), ('legacy', LEGACY, ['--legacy'])]:
            subprocess.run(['python3', str(HERE / 'build_dist.py'), commit, str(cls.root / name), *extra], check=True, stdout=subprocess.DEVNULL)

    @classmethod
    def tearDownClass(cls):
        cls.workspace.cleanup()

    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.path = Path(self.temp.name) / 'candidate'
        shutil.copytree(self.root / 'candidate', self.path)
        self.original = self.metadata()
        self.manifest_hash = sha256((self.path / 'manifest.json').read_bytes())

    def metadata(self):
        return json.loads((self.path / 'manifest.json').read_text())

    def rewrite(self, metadata):
        (self.path / 'manifest.json').write_text(json.dumps(metadata, sort_keys=True))
        return sha256((self.path / 'manifest.json').read_bytes())

    def verify(self, sha=None, sha256_override=None, manifest=None):
        return verify_dist(self.path, sha or self.sha, sha256_override or self.original['dist_sha256'], manifest or self.manifest_hash)

    def test_exact_pins_pass(self):
        self.verify()

    def test_wrong_external_source_fails(self):
        with self.assertRaises(ValueError):
            self.verify(sha='0' * 40)

    def test_wrong_external_zip_hash_fails(self):
        with self.assertRaises(ValueError):
            self.verify(sha256_override='0' * 64)

    def test_manifest_tamper_fails_even_with_correct_zip(self):
        value = self.metadata()
        value['git_version'] = 'tampered'
        self.rewrite(value)
        with self.assertRaisesRegex(ValueError, 'External manifest SHA256'):
            self.verify()

    def test_omitted_manifest_entry_fails_even_with_new_manifest_pin(self):
        value = self.metadata()
        value['files'].pop('README.md')
        changed = self.rewrite(value)
        with self.assertRaisesRegex(ValueError, 'Complete archive file manifest mismatch'):
            self.verify(manifest=changed)

    def test_repacked_zip_fails_original_external_pin(self):
        path = self.path / self.original['archive']
        with path.open('ab') as stream:
            stream.write(b'different bytes')
        with self.assertRaises(ValueError):
            self.verify()

    def test_legacy_manifest_independent_of_archive_encoding_but_not_content(self):
        self.path = Path(self.temp.name) / 'legacy'
        shutil.copytree(self.root / 'legacy', self.path)
        metadata = self.metadata()
        original = self.path / metadata['archive']
        verify_dist(self.path, LEGACY, metadata['dist_sha256'], legacy=True)
        temp = self.path / 'repack.zip'
        # Same immutable logical files can be encoded with another ZIP method.
        with zipfile.ZipFile(original) as before, zipfile.ZipFile(temp, 'w', compression=zipfile.ZIP_STORED) as after:
            after.comment = before.comment
            for info in before.infolist():
                info.create_system = 3
                info.external_attr = ((stat.S_IFDIR | 0o755) if info.is_dir() else (stat.S_IFREG | 0o644)) << 16
                after.writestr(info, before.read(info), compress_type=zipfile.ZIP_STORED)
        temp.replace(original)
        data = original.read_bytes()
        metadata.update(dist_sha256=sha256(data), dist_sha1=hashlib.sha1(data).hexdigest(), bytes=len(data))
        pin = self.rewrite(metadata)
        verify_dist(self.path, LEGACY, metadata['dist_sha256'], pin, legacy=True)
        # A self-consistent tampered legacy archive and newly asserted byte hash
        # still cannot replace the independently frozen original file identity.
        with zipfile.ZipFile(original) as before, zipfile.ZipFile(temp, 'w') as after:
            after.comment = before.comment
            for info in before.infolist():
                data = before.read(info)
                if info.filename.endswith('/README.md'):
                    data += b'changed legacy file'
                    metadata['files']['README.md'] = {'sha256': sha256(data), 'bytes': len(data)}
                after.writestr(info, data)
        temp.replace(original)
        data = original.read_bytes()
        metadata.update(dist_sha256=sha256(data), dist_sha1=hashlib.sha1(data).hexdigest(), bytes=len(data))
        pin = self.rewrite(metadata)
        with self.assertRaisesRegex(ValueError, 'Historical 1.3.2 logical file manifest mismatch'):
            verify_dist(self.path, LEGACY, metadata['dist_sha256'], pin, legacy=True)


if __name__ == '__main__':
    unittest.main()
