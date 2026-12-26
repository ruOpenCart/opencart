"""Isolated RE1 component upgrade and rollback test. Never accepts a production URL."""
from hashlib import sha256
from json import loads
from pathlib import Path
from zipfile import ZipFile
import os
import secrets
import subprocess

here = Path(__file__).resolve().parent
project = 're-stable-' + secrets.token_hex(6)
env = dict(os.environ, RE6_SECRET=secrets.token_hex(8))
cmd = ['docker', 'compose', '-p', project, '-f', str(here / 'stable-upgrade.yml')]


def compose(*args):
    subprocess.run(cmd + list(args), env=env, check=True, timeout=420)


if __name__ == '__main__':
    if not (here.parent / 'dist/opencart-4.1.0.4.RE1.zip').is_file():
        raise FileNotFoundError('RE1')
    for name in ('admin', 'seo', 'updater', 'theme_ai_simple'):
        directory = here.parent / 'build/packages/ai-1.1.0' if name == 'theme_ai_simple' else here.parents[1] / name / 'dist'
        package = directory / f'ocn_{name}.ocmod.zip'
        digest = sha256(package.read_bytes()).hexdigest()
        if name == 'theme_ai_simple' and digest != '426e6b1637c15ca86fce3f66f813624634609c14e66c8a4f0e8d49da1654ed8f':
            raise ValueError('Expected public AI Simple 1.1.0')
        with ZipFile(package) as release:
            version = loads(release.read('install.json'))['version']
            print(name, version, digest, flush=True)
            if version != ('1.0.0' if name == 'updater' else '1.1.0'):
                raise ValueError(name)
    try:
        compose('up', '-d', '--wait', '--pull', 'never', 'shop')
        compose('exec', '-T', '--user', 'www-data', 'shop', 'php', '-d', 'auto_prepend_file=', '/input/test.php', 'test')
    finally:
        compose('down', '--volumes')
        for args in (['ps', '-aq'], ['network', 'ls', '-q']):
            if subprocess.check_output(['docker', *args, '--filter', 'label=com.docker.compose.project=' + project]).strip():
                raise RuntimeError('Cleanup incomplete: ' + project)
        print('Cleaned', project)
