"""Restore one live cloud snapshot into the isolated 4360 rehearsal (no source shop)."""
from pathlib import Path
import json
import re
import subprocess


def queued_download(src, env, provider, ident, digest):
    """Use the production queue and worker with a fresh vault and an external receipt."""
    php = r"""
        require 'extension/ocn_backup/system/library/runtime.php';
        require 'extension/ocn_backup/system/library/cloud_queue.php';
        $engine = \OcnBackup\Runtime::open(getenv('OCN_WEBROOT'), getenv('OCN_DB_HOST'), 3306,
            getenv('OCN_DB_USER'), getenv('OCN_DB_PASSWORD'), getenv('OCN_DB_DATABASE'), getenv('OCN_PREFIX'));
        $queue = new \OcnBackup\CloudQueue($engine);
        [$provider,$action,$id,$digest] = json_decode(stream_get_contents(STDIN),true,8,JSON_THROW_ON_ERROR);
        $state = $queue->status()['providers'][$provider];
        if (!$state['connected'] || $state['enabled'] || $state['keep']) exit(1);
        if ($action === 'check') {
            $local = $engine->status()['copies'];
            exit((int)($state['job']['state'] !== 'done' || count($local) !== 1
                || $local[0]['id'] !== $id || !hash_equals($digest, $local[0]['sha256'])));
        }
        if ($engine->status()['copies']) exit(1);
        if ($action === 'list') $queue->enqueue($provider,'list');
        else $queue->enqueue($provider,'download',$id,$digest);
    """
    for action in ('list', 'download', 'check'):
        run = subprocess.run(src + ['php', 'extension/ocn_backup/system/cloud.php', 'worker'], env=env,
                             stdout=subprocess.PIPE, timeout=2400)
        if run.returncode or json.loads(run.stdout)[provider] != ('idle' if action == 'list' else 'done'):
            raise RuntimeError('Cloud worker did not finish')
        subprocess.run(src + ['php', '-d', 'zend.exception_ignore_args=1', '-r', php], env=env,
                       input=json.dumps([provider, action, ident, digest]).encode(), timeout=60, check=True)
    print('Queue: external receipt matched the newly imported local point', flush=True)


def pull(cmd, env, provider, receipt):
    point = json.loads(receipt.read_text(encoding='utf-8-sig'))
    ident, digest = point['id'], point['sha256']
    if not re.fullmatch('[a-f0-9]{32}', ident) or not re.fullmatch('[a-f0-9]{64}', digest):
        raise ValueError('Invalid snapshot identity')
    src = cmd + ['exec', '-T', '-u', 'www-data', 'pull']
    dst = cmd + ['exec', '-T', 'test']
    if env.get('TRIAL_QUEUE') == '1':
        queued_download(src, env, provider, ident, digest)
    else:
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
