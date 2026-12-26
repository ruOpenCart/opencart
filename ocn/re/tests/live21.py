"""Test published 1.0.1 assets on disposable RE1. Uses 42 public GitHub API calls.

Run after catalog publication. With --inspect set RE_INSPECT to an ephemeral admin
password, then touch the marker shown after each stage. Never pass a production URL.
"""
import argparse
import hashlib
import json
import os
from pathlib import Path
import secrets
import socket
import subprocess
import tempfile
import time
from zipfile import ZipFile

from stable21 import NAMES

TESTS = Path(__file__).resolve().parent
UPDATER = TESTS.parents[1] / 'updater/dist/1.0.0/ocn_updater.ocmod.zip'
BUILD = TESTS.parent / 'build'
PROJECT = 're-live21-' + secrets.token_hex(6)


def targets():
    expected = {}
    for name in NAMES:
        code = 'ocn_' + name
        path = TESTS.parents[1] / name / 'dist/1.0.1' / (code + '.ocmod.zip')
        digest = hashlib.sha256(path.read_bytes()).hexdigest()
        if path.with_suffix('.zip.sha256').read_text().split()[0] != digest:
            raise ValueError('Local checksum: ' + code)
        with ZipFile(path) as archive:
            meta = json.loads(archive.read('install.json'))
            if meta['version'] != '1.0.1' or meta['code'] != code:
                raise ValueError('Local metadata: ' + code)
        expected[code] = digest
    return expected


def inspect(stage):
    marker = BUILD / (PROJECT + '.' + stage)
    print(f'Inspect {stage} http://127.0.0.1:4386/admin/ until {marker.name} exists in {BUILD}', flush=True)
    deadline = time.monotonic() + (4200 if stage == 'retry' else 1800)
    while not marker.exists():
        if time.monotonic() > deadline:
            raise TimeoutError(stage)
        time.sleep(1)
    marker.unlink()


def run():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--inspect', action='store_true')
    options = parser.parse_args()
    if options.inspect and len(os.environ.get('RE_INSPECT', '')) < 12:
        parser.error('Set a disposable RE_INSPECT password for interactive use')
    env = dict(os.environ, RE6_SECRET=secrets.token_hex(8))
    env.setdefault('RE_INSPECT', secrets.token_hex(12))
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 4386))
    BUILD.mkdir(exist_ok=True)
    with tempfile.TemporaryDirectory(dir=BUILD) as temp:
        directory = Path(temp)
        sums = directory / 'expected.json'
        sums.write_text(json.dumps(targets()), encoding='utf8')
        # Only checksums are mounted for the 21 targets. Their ZIPs must come from GitHub.
        mounts = [{'type': 'bind', 'source': path.as_posix(), 'target': '/input/' + name, 'read_only': True}
                  for path, name in [(sums, 'expected.json'), (TESTS / 'live21.php', 'test.php'),
                                     (UPDATER, 'ocn_updater.ocmod.zip')]]
        override = directory / 'compose.json'
        override.write_text(json.dumps({'services': {'shop': {'volumes': mounts}}}), encoding='utf8')
        cmd = ['docker', 'compose', '-p', PROJECT, '-f', str(TESTS / 'live-catalog.yml'), '-f', str(override)]

        def compose(*args):
            subprocess.run(cmd + list(args), env=env, check=True, timeout=900)

        try:
            compose('up', '-d', '--wait', '--pull', 'never', 'shop')
            for stage in ('before', 'update', 'restore'):
                while True:
                    try:
                        compose('exec', '-T', '--user', 'www-data', 'shop', 'php', '/input/test.php', stage)
                        break
                    except subprocess.CalledProcessError as error:
                        if not options.inspect or error.returncode != 75:
                            raise
                        # Resume after rate-limit reset without repeating successful HTTP operations.
                        inspect('retry')
                if options.inspect:
                    inspect(stage)
        finally:
            compose('down')
            for command in (['ps', '-aq'], ['network', 'ls', '-q']):
                if subprocess.check_output(['docker', *command, '--filter', 'label=com.docker.compose.project=' + PROJECT]).strip():
                    raise RuntimeError('Incomplete cleanup: ' + PROJECT)
            print('Cleaned', PROJECT)


if __name__ == '__main__':
    run()
