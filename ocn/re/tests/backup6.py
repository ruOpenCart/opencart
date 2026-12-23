"""Isolated RE1 upgrade and full recovery test. Never accepts a production URL."""
from pathlib import Path
import os
import secrets
import subprocess

here = Path(__file__).resolve().parent
project = 're6-sol-' + secrets.token_hex(6)
env = dict(os.environ, RE6_SECRET=secrets.token_hex(8), RE6_PROBE=secrets.token_hex(14))
cmd = ['docker', 'compose', '-p', project, '-f', str(here / 'backup6.yml')]


def compose(*args):
    subprocess.run(cmd + list(args), env=env, check=True, timeout=420)


if __name__ == '__main__':
    for name in ('RE1', 'RE2-local'):
        if not (here.parent / 'dist' / f'opencart-4.1.0.4.{name}.zip').is_file():
            raise FileNotFoundError(name)
    try:
        compose('up', '-d', '--wait', '--pull', 'never', 'shop')
        compose('exec', '-T', '--user', 'www-data', 'shop', 'php', '-d', 'auto_prepend_file=', '/input/backup6.php', 'test')
    finally:
        compose('down')
        for args in (['ps', '-aq'], ['network', 'ls', '-q']):
            if subprocess.check_output(['docker', *args, '--filter', 'label=com.docker.compose.project=' + project]).strip():
                raise RuntimeError('Cleanup incomplete: ' + project)
        print('Cleaned', project)
