"""Rehearse the latest completed 4360 full snapshot without exposing the trial to the network."""
import os
from pathlib import Path
import secrets
import subprocess

project = 're6-vault-' + secrets.token_hex(5)
env = dict(os.environ, TRIAL_ROOT=secrets.token_hex(18), TRIAL_SECRET=secrets.token_hex(18))
cmd = ['docker', 'compose', '-p', project, '-f', str(Path(__file__).with_suffix('.yml'))]


def compose(*args):
    subprocess.run(cmd + list(args), env=env, check=True, timeout=360)


if __name__ == '__main__':
    try:
        compose('up', '-d', '--pull', 'never', '--wait')
        compose('exec', '-T', '-u', 'www-data', 'test', 'php', '/input/test.php')
        compose('exec', '-T', '-d', '-u', 'www-data', 'test', 'php', '-S', '127.0.0.1:8020', '-t', '/var/www/trial/web')
        for path, marker in [('/', 'common-home'), ('/admin/index.php?route=common/login', 'form-login')]:
            compose('exec', '-T', '-u', 'www-data', 'test', 'sh', '-ec',
                    f"curl --retry 3 --retry-connrefused -fsS 'http://127.0.0.1:8020{path}' -o /tmp/page -w '%{{http_code}}' | grep -qx 200 && grep -qi '{marker}' /tmp/page && ! grep -Ei 'Fatal error:|Warning:|Deprecated:' /tmp/page >/dev/null")
            print('HTTP OK', path, flush=True)
    finally:
        compose('down')
        for args in (['ps', '-aq'], ['network', 'ls', '-q']):
            if subprocess.check_output(['docker', *args, '--filter', 'label=com.docker.compose.project=' + project]).strip():
                raise RuntimeError('Cleanup incomplete')
        print('Cleaned', project)
