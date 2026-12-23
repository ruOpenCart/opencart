"""Restore one live cloud snapshot into the isolated 4360 rehearsal (no source shop)."""
from pathlib import Path
import json
import re
import subprocess


def pull(cmd, env, provider, receipt):
    point = json.loads(receipt.read_text(encoding='utf-8-sig'))
    ident, digest = point['id'], point['sha256']
    if not re.fullmatch('[a-f0-9]{32}', ident) or not re.fullmatch('[a-f0-9]{64}', digest):
        raise ValueError('Invalid snapshot identity')
    src = cmd + ['exec', '-T', '-u', 'www-data', 'pull']
    dst = cmd + ['exec', '-T', 'test']
    run = subprocess.run(src + ['php', 'extension/ocn_backup/system/cloud.php', 'download', provider, ident, digest],
                         env=env, stdout=subprocess.PIPE, timeout=2400)
    if run.returncode or json.loads(run.stdout)['state'] != 'downloaded':
        raise RuntimeError('Archive not verified')
    print('API: verified and decrypted in an empty vault', flush=True)
    # Only transfer the authenticated snapshot, no tokens, credentials or unrelated files.
    subprocess.run(dst + ['install', '-d', '-m', '0700', '-o', 'www-data', '/source/vault'], env=env, check=True)
    with subprocess.Popen(src + ['tar', '-C', '/var/www/import', '-cf', '-', ident], env=env, stdout=subprocess.PIPE) as pipe:
        subprocess.run(dst + ['su', '-s', '/bin/sh', 'www-data', '-c', 'tar -C /source/vault -xf -'],
                       stdin=pipe.stdout, env=env, timeout=180, check=True)
        if pipe.wait(timeout=10):
            raise RuntimeError('Snapshot transfer failed')
    subprocess.run(cmd + ['stop', '-t', '2', 'pull'], check=True, env=env)
    point = dict(id=ident, sha256=digest, source='api')
    subprocess.run(dst + ['sh', '-ec', 'cat > /source/vault/job.json; chmod 0500 /source/vault'],
                   input=json.dumps(point).encode(), env=env, check=True)
