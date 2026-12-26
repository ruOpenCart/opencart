"""Clean original OpenCart 4.1.0.4 via git tag. All requests stay in an internal Docker network."""
from pathlib import Path
from zipfile import ZipFile
import hashlib
import json
import os
import secrets
import shutil
import subprocess
import tempfile
from stable21 import NAMES

HERE = Path(__file__).resolve().parent
OCN = HERE.parents[1]
AI_SHA = '426e6b1637c15ca86fce3f66f813624634609c14e66c8a4f0e8d49da1654ed8f'


def stage(directory):
    for name in ['language_russian', *NAMES, 'theme_ai_simple']:
        filename = f'ocn_{name}.ocmod.zip'
        archive = OCN / name / 'dist/1.0.1' / filename
        if name == 'theme_ai_simple':
            archive = HERE.parent / 'build/packages/ai-1.1.0' / filename
            digest = AI_SHA
        elif name == 'language_russian':
            archive = OCN / 'language/dist' / filename
            digest = None
        else:
            digest = Path(str(archive) + '.sha256').read_text().split()[0]
        target = directory / filename
        shutil.copyfile(archive, target)
        if digest and hashlib.sha256(target.read_bytes()).hexdigest() != digest:
            raise ValueError(f'Invalid SHA-256: {name}')
        with ZipFile(target) as package:
            meta = json.loads(package.read('install.json'))
            if meta['code'] != 'ocn_' + name or (name in NAMES and meta['version'] != '1.0.1'):
                raise ValueError(f'Invalid module: {name}')
    subprocess.run(['git', '-C', OCN.parent, 'archive', '--format=zip', '-o', directory / 'core.zip',
                    '4.1.0.4', 'upload'], check=True)


def test(directory):
    project = 'ocn-vanilla21-' + secrets.token_hex(6)
    env = dict(os.environ, RE6_SECRET=secrets.token_hex(8), OCN_VANILLA_FIXTURES=directory.as_posix())
    cmd = ['docker', 'compose', '-p', project, '-f', str(HERE / 'accept21-vanilla.yml')]

    def compose(*args):
        subprocess.run([*cmd, *args], env=env, check=True, timeout=420)

    try:
        compose('up', '-d', '--wait', '--pull', 'never', 'shop')
        for ai in ('0', '1'):
            for script in ('accept21-forms.php', 'accept21-front.php'):
                if (HERE / script).exists():
                    compose('cp', str(HERE / script), 'shop:/tmp/' + script)
            for script in ['/input/vanilla.php', '/tmp/accept21-forms.php', '/tmp/accept21-front.php']:
                compose('exec', '-T', '--user', 'www-data', '-e', 'APP_PORT=80',
                        '-e', 'AI_SIMPLE=' + ai, 'shop', 'php', script)
    finally:
        compose('down', '--volumes')
        for check in (['ps', '-aq'], ['network', 'ls', '-q']):
            if subprocess.check_output(['docker', *check, '--filter', 'label=com.docker.compose.project=' + project]).strip():
                raise RuntimeError('Cleanup incomplete: ' + project)
        print('Cleaned', project)


if __name__ == '__main__':
    with tempfile.TemporaryDirectory(dir=HERE.parent / 'build') as tmp:
        stage(Path(tmp))
        test(Path(tmp))
