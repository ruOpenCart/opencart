"""Stage 10. Never connects to an existing store. One ephemeral database at a time."""
import hashlib
import json
import os
import secrets
import subprocess
import sys
from pathlib import Path
from zipfile import ZipFile

root = Path(__file__).resolve().parents[1]


def verify():
    archive = root / 'dist/opencart-4.1.0.4.RE2.zip'
    expected = archive.with_suffix('.zip.sha256').read_text().split()[0].lower()
    if hashlib.sha256(archive.read_bytes()).hexdigest() != expected:
        raise RuntimeError('RE2 SHA-256')
    print('RE2', expected, flush=True)
    with ZipFile(archive) as re2:
        for p in json.loads((root / 'release.json').read_bytes())['packages']:
            file = p['code'] + '.ocmod.zip'
            data = re2.read('upload/system/storage/marketplace/' + file)
            if hashlib.sha256(data).hexdigest() != p['sha256']:
                raise RuntimeError(file)
            if p['code'] in ('ocn_updater', 'ocn_exchange', 'ocn_seo'):
                if data != (root / 'build/packages' / file).read_bytes():
                    raise RuntimeError('Unexpected cached package ' + file)
    for version, digest in {
        '1.0.1': 'e14de013516cbde2b476cc48aa6047387e6f187829fb875894af091773f9bdf2',
        '1.1.0': '89c7a87f2737e6097cf36960342bb9a0ba192ff87776a282b72ab1fd3c5269d9'
    }.items():
        file = root.parent / 'exchange/dist' / version / 'ocn_exchange.ocmod.zip'
        if hashlib.sha256(file.read_bytes()).hexdigest() != digest:
            raise RuntimeError('Intermediate Exchange ' + version)


def run(db, php):
    project = 're10-up-' + secrets.token_hex(5)
    print(project, db, php, flush=True)
    env = dict(os.environ, RE6_SECRET=secrets.token_hex(8), RE10_DB=db, RE10_PHP=php)
    cmd = ['docker', 'compose', '-p', project, '-f', str(root / 'tests/upgrade10.yml')]

    def compose(*args):
        subprocess.run(cmd + list(args), env=env, check=True, timeout=420)

    try:
        compose('up', '-d', '--wait', '--pull', 'never', 'shop')
        compose('exec', '-T', '--user', 'www-data', 'shop', 'php', '-d', 'auto_prepend_file=', '/input/test.php', 'test')
    finally:
        compose('down', '--volumes')
        for args in (['ps', '-aq'], ['network', 'ls', '-q'], ['volume', 'ls', '-q']):
            if subprocess.check_output(['docker', *args, '--filter', 'label=com.docker.compose.project=' + project]).strip():
                raise RuntimeError('Cleanup incomplete: ' + project)
        print('Cleaned', project, flush=True)


if __name__ == '__main__':
    verify()
    targets = {'maria': ('mariadb:11.4', 'ocn-php:8.1.34'), 'mysql': ('mysql:8.4.13', 'ocn-php:8.6.1')}
    for target in sys.argv[1:] or targets:
        run(*targets[target])
