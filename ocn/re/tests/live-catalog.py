"""Run on disposable RE1 only. Network access to the public catalog and GitHub required.

Optional --inspect waits at each checkpoint for the printed marker file. Set
RE_INSPECT to a one-time password for admin on http://127.0.0.1:4386/admin/.
"""
from argparse import ArgumentParser
from pathlib import Path
from time import monotonic, sleep
import os
import secrets
import socket
import subprocess

tests = Path(__file__).resolve().parent
project = 're-live-' + secrets.token_hex(6)
env = dict(os.environ, RE6_SECRET=secrets.token_hex(8))
env.setdefault('RE_INSPECT', secrets.token_hex(12))
cmd = ['docker', 'compose', '-p', project, '-f', str(tests / 'live-catalog.yml')]


def compose(*args):
    subprocess.run(cmd + list(args), env=env, check=True, timeout=600)


def inspect(stage):
    marker = tests.parent / 'build' / (project + '.' + stage)
    marker.parent.mkdir(exist_ok=True)
    print(f'Inspect {stage} on http://127.0.0.1:4386/admin/ until {marker} exists', flush=True)
    deadline = monotonic() + 1200
    while not marker.exists():
        if monotonic() > deadline:
            raise TimeoutError(stage)
        sleep(1)
    marker.unlink()


if __name__ == '__main__':
    parser = ArgumentParser(description=__doc__)
    parser.add_argument('--inspect', action='store_true')
    args = parser.parse_args()
    if args.inspect and not os.environ.get('RE_INSPECT'):
        parser.error('Set a disposable RE_INSPECT password for --inspect')
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 4386))
    for path in (tests.parent / 'dist/opencart-4.1.0.4.RE1.zip',
                 tests.parents[1] / 'updater/dist/1.0.0-beta.22/ocn_updater.ocmod.zip'):
        if not path.is_file():
            raise FileNotFoundError(path)
    try:
        compose('up', '-d', '--wait', '--pull', 'never', 'shop')
        for stage in ('before', 'after', 'rollback'):
            try:
                compose('exec', '-T', '--user', 'www-data', 'shop', 'php', '/input/test.php', stage)
            except subprocess.CalledProcessError:
                if args.inspect:
                    inspect('failure')
                raise
            if args.inspect and stage != 'rollback':
                inspect(stage)
    finally:
        compose('down')
        for command in (['ps', '-aq'], ['network', 'ls', '-q']):
            if subprocess.check_output(['docker', *command, '--filter', 'label=com.docker.compose.project=' + project]).strip():
                raise RuntimeError('Cleanup incomplete: ' + project)
        print('Cleaned', project)
