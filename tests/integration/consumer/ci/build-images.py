#!/usr/bin/env python3
"""Build portable test-only images from the frozen official runtime references."""
import argparse
import json
from pathlib import Path
import re
import shlex
import subprocess
import tempfile

HERE = Path(__file__).resolve().parent
FIXTURES = HERE.parent
LOCK = json.loads((HERE / 'runtime-lock.json').read_text())
SUITES = ('all', 'compatibility', 'browser', 'upgrade', 'roundtrip', 'quality', 'source', 'dev')


def docker(*args):
    return subprocess.check_output(['docker', *args], text=True).strip()


def image_id(reference):
    identifier = docker('image', 'inspect', '--format', '{{.Id}}', reference)
    if not re.fullmatch('sha256:[a-f0-9]{64}', identifier):
        raise ValueError('Unexpected Docker image identity')
    return identifier


def pinned_image(entry):
    reference = entry['image']
    if not re.search('@sha256:[a-f0-9]{64}$', reference):
        raise ValueError('Expected immutable public image reference')
    try:
        identifier = image_id(reference)
    except subprocess.CalledProcessError:
        subprocess.run(['docker', 'pull', '--platform', LOCK['platform'], reference], check=True)
        identifier = image_id(reference)
    return identifier


def build(dockerfile, tag, args):
    with tempfile.TemporaryDirectory(prefix='moontrail-ci-image-') as temp:
        path = Path(temp) / 'Dockerfile'
        path.write_bytes(dockerfile.read_bytes())
        command = ['docker', 'build', '--platform', LOCK['platform'], '--pull=false', '--tag', tag]
        for name, value in args.items():
            command.extend(['--build-arg', f'{name}={value}'])
        subprocess.run([*command, temp], check=True)
    return image_id(tag)


def runtime(identifier, version, pdo=False, redis=False):
    result = docker('run', '--rm', '--network', 'none', '--read-only', '--tmpfs', '/tmp:rw,nosuid,nodev,size=16m',
                    '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges', '--entrypoint', 'php', identifier, '-r',
                    'echo json_encode(["php"=>PHP_VERSION,"pdo"=>PDO::getAvailableDrivers(),"redis"=>phpversion("redis"),"bcmath"=>extension_loaded("bcmath")],JSON_THROW_ON_ERROR);')
    actual = json.loads(result)
    composer = docker('run', '--rm', '--network', 'none', '--read-only', '--tmpfs', '/tmp:rw,nosuid,nodev,size=16m',
                      '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges', '--entrypoint', 'composer', identifier, '--version')
    if actual['php'] != version or not actual['bcmath'] or 'sqlite' not in actual['pdo'] or not composer.startswith(f'Composer version {LOCK["composer"]["version"]} '):
        raise ValueError('Physical PHP/Composer runtime differs from frozen versions')
    if pdo and set(actual['pdo']) != {'sqlite', 'mysql', 'pgsql'}:
        raise ValueError('Required physical PDO drivers unavailable')
    if redis and actual['redis'] != LOCK['redis']['php_extension']:
        raise ValueError('Required physical phpredis version unavailable')
    return {**actual, 'composer': LOCK['composer']['version']}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('suite', choices=SUITES)
    parser.add_argument('output', type=Path)
    parser.add_argument('--php', choices=('8.2','8.3','8.4'), help='Build only selected PHP in a dev-compatibility job')
    args = parser.parse_args()
    output = args.output.resolve()
    output.mkdir(mode=0o700, parents=True, exist_ok=False)
    suite = args.suite
    versions = ('8.2', '8.3', '8.4') if suite in ('all', 'compatibility', 'browser', 'dev') else (('8.3',) if suite in ('upgrade', 'roundtrip') else ('8.4',))
    if args.php:
        if suite!='dev': raise ValueError('Explicit PHP is only for dev compatibility jobs')
        versions=(args.php,)
    images, variables, tags = {}, {}, {}
    for php in versions:
        entry = LOCK['php'][php]
        tag = f'moontrail-ci-php:{php}'
        identifier = build(FIXTURES / 'Dockerfile.php-test', tag, {'PHP_BASE': entry['image'], 'COMPOSER_BASE': LOCK['composer']['image']})
        tags[php] = tag
        variables[f'MOONTRAIL_PHP{php.replace(".", "")}_IMAGE'] = identifier
        images[f'php-{php}'] = {'id': identifier, 'base': entry['image'], 'composer_base': LOCK['composer']['image'], 'runtime': runtime(identifier, entry['version'])}
    if suite in ('all', 'upgrade', 'roundtrip'):
        db = build(FIXTURES / 'upgrade' / 'Dockerfile.php-db-test', 'moontrail-ci-db:8.3', {'PHP_TEST_BASE': tags['8.3']})
        variables['MOONTRAIL_DB_PHP_IMAGE'] = db
        images['php-db'] = {'id': db, 'base': images['php-8.3']['id'], 'runtime': runtime(db, LOCK['php']['8.3']['version'], pdo=True)}
        if suite in ('all', 'roundtrip'):
            identifier = build(FIXTURES / 'roundtrip' / 'Dockerfile.php-redis-test', 'moontrail-ci-db-redis:8.3', {'PHP_DB_BASE': 'moontrail-ci-db:8.3'})
            variables['MOONTRAIL_DB_REDIS_PHP_IMAGE'] = identifier
            images['php-db-redis'] = {'id': identifier, 'base': db, 'runtime': runtime(identifier, LOCK['php']['8.3']['version'], pdo=True, redis=True)}
    if suite in ('all', 'source'):
        identifier = build(FIXTURES / 'roundtrip' / 'Dockerfile.php-source-test', 'moontrail-ci-source:8.4', {'PHP_TEST_BASE': tags['8.4']})
        variables['MOONTRAIL_PROBE_IMAGE'] = identifier
        images['php-source'] = {'id': identifier, 'base': images['php-8.4']['id'], 'runtime': runtime(identifier, LOCK['php']['8.4']['version'], pdo=True, redis=True)}
    if suite in ('all', 'upgrade', 'roundtrip', 'source'):
        for key in ('mysql', 'pgsql', 'redis'):
            if key == 'redis' and suite == 'upgrade':
                continue
            entry = LOCK[key]
            identifier = pinned_image(entry)
            variables[f'MOONTRAIL_{key.upper()}_IMAGE'] = identifier
            images[key] = {'id': identifier, 'base': entry['image'], 'expected_version': entry['version']}
    (output / 'runtime.env').write_text(''.join(f'export {name}={shlex.quote(value)}\n' for name, value in sorted(variables.items())))
    (output / 'runtime-images.json').write_text(json.dumps({'suite': suite, 'platform': LOCK['platform'], 'images': images}, indent=2, sort_keys=True) + '\n')
    print('PASS portable frozen physical image runtime verification')


if __name__ == '__main__':
    main()
