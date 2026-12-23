"""Isolated RE2 scheduled backup and retention test. Never accepts a production URL."""
from pathlib import Path
import os
import secrets
import subprocess

here = Path(__file__).resolve().parent
project = 're7-sol-' + secrets.token_hex(6)
env = dict(os.environ, RE7_SECRET=secrets.token_hex(8), RE7_PROBE=secrets.token_hex(14))
cmd = ['docker', 'compose', '-p', project, '-f', str(here / 'rotation7.yml')]


def compose(*args):
    subprocess.run(cmd + list(args), env=env, check=True, timeout=420)


if __name__ == '__main__':
    if not (here.parent / 'dist' / 'opencart-4.1.0.4.RE2-local.zip').is_file():
        raise FileNotFoundError('RE2-local')
    php = ('exec', '-T', '--user', 'www-data', 'shop', 'php')
    try:
        compose('up', '-d', '--wait', '--pull', 'never', 'shop')
        compose(*php, '/input/rotation7.php', 'enable')
        compose(*php, 'extension/ocn_backup/system/cron.php')
        compose(*php, '/input/rotation7.php', 'verify')
    finally:
        compose('down')
        for args in (['ps', '-aq'], ['network', 'ls', '-q']):
            if subprocess.check_output(['docker', *args, '--filter', 'label=com.docker.compose.project=' + project]).strip():
                raise RuntimeError('Cleanup incomplete: ' + project)
        print('Cleaned', project)
