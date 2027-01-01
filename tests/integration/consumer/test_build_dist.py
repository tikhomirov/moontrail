"""Synthetic negative controls for the release archive verifier (no extraction)."""

from pathlib import Path
import stat
import tempfile
import unittest
import warnings
import zipfile

from build_dist import archive_manifest, candidate_errors, git


class ArchiveVerificationTest(unittest.TestCase):
    def setUp(self):
        self.sha = git('rev-parse', 'HEAD').decode().strip()
        self.prefix = f'moontrail-{self.sha}/'
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.archive = Path(self.temp.name) / 'probe.zip'

    def write(self, entries, comment=None):
        with zipfile.ZipFile(self.archive, 'w') as archive:
            archive.comment = self.sha.encode() if comment is None else comment
            with warnings.catch_warnings():
                warnings.simplefilter('ignore', UserWarning)
                for name, mode in entries:
                    info = zipfile.ZipInfo(name)
                    info.create_system = 3
                    info.external_attr = mode << 16
                    archive.writestr(info, b'synthetic fixture')

    def test_exact_regular_file(self):
        self.write([(self.prefix + 'composer.json', stat.S_IFREG | 0o644)])
        entries, _ = archive_manifest(self.archive, self.sha)
        self.assertEqual(list(entries), ['composer.json'])

    def test_traversal_and_foreign_prefix(self):
        for name in (self.prefix + '../outside', '/absolute', 'other/composer.json', self.prefix + 'dir\\escape'):
            with self.subTest(name=name):
                self.write([(name, stat.S_IFREG | 0o644)])
                with self.assertRaisesRegex(ValueError, 'Unsafe/duplicate'):
                    archive_manifest(self.archive, self.sha)

    def test_symlink_rejected(self):
        self.write([(self.prefix + 'composer.json', stat.S_IFLNK | 0o777)])
        with self.assertRaisesRegex(ValueError, 'Non-regular'):
            archive_manifest(self.archive, self.sha)

    def test_duplicate_rejected(self):
        name = self.prefix + 'composer.json'
        self.write([(name, stat.S_IFREG | 0o644), (name, stat.S_IFREG | 0o644)])
        with self.assertRaisesRegex(ValueError, 'Unsafe/duplicate'):
            archive_manifest(self.archive, self.sha)

    def test_wrong_commit_comment_rejected(self):
        self.write([(self.prefix + 'composer.json', stat.S_IFREG | 0o644)], b'wrong')
        with self.assertRaisesRegex(ValueError, 'commit comment mismatch'):
            archive_manifest(self.archive, self.sha)

    def test_private_and_broken_public_link_rejected(self):
        errors = candidate_errors({'src/auth.json': {}, 'README.md': {}}, {'README.md': b'[missing](docs/missing.md)'})
        self.assertIn('Unexpected distribution file: src/auth.json', errors)
        self.assertIn('Broken/unsafe public relative link: README.md -> docs/missing.md', errors)
        self.assertIn('Missing required public file: docs/security-record-boundary.md', errors)

    def test_accidentally_excluded_tracked_runtime_file_rejected(self):
        errors = candidate_errors({}, {}, {'src/Support/RequiredRuntime.php'})
        self.assertIn('Missing tracked public runtime file: src/Support/RequiredRuntime.php', errors)


if __name__ == '__main__':
    unittest.main()
