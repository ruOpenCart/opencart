"""Rehearse the latest completed 4360 full snapshot without exposing the trial to the network."""
import os
import sys
from pathlib import Path
import secrets
import subprocess

project = 're6-vault-' + secrets.token_hex(5)
env = dict(os.environ, TRIAL_ROOT=secrets.token_hex(18), TRIAL_SECRET=secrets.token_hex(18))
cmd = ['docker', 'compose', '-p', project, '-f', str(Path(__file__).with_suffix('.yml'))]


def compose(*args):
    payload = sys.stdin.buffer.readline(4096) if len(sys.argv) == 2 and args[-1] == '/input/test.php' else None
    subprocess.run(cmd + list(args), env=env, check=True, timeout=360, input=payload)


if __name__ == '__main__':
    api = len(sys.argv) == 3 and sys.argv[1] in ('yandex', 'google', 'dropbox')
    if api:
        from api8 import pull
        cmd.extend(['-f', str(Path(__file__).with_name('api8.yml'))])
        env['TRIAL_INPUT'] = './vault6.php:/input/isolated.php:ro'
    elif len(sys.argv) > 1:
        archive = Path(sys.argv[1]).resolve(strict=True)
        if not archive.is_file() or archive.suffix != '.ocnbk':
            raise ValueError('Encrypted archive required')
        env['TRIAL_INPUT'] = archive.as_posix() + ':/source/archive.ocnbk:ro'
    try:
        compose('up', '-d', '--pull', 'never', '--wait')
        if api:
            pull(cmd, env, sys.argv[1], Path(sys.argv[2]))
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
