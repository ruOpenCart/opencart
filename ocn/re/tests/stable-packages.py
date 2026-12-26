"""Read-only preflight. Requires gh CLI. Exit 1 for pending packages, 2 for API errors."""
import hashlib
import json
import re
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[3]
SPECIAL = {
    'ocn_language_russian': ('language', 'opencart-language-russian-4'),
    'ocn_theme_ai_simple': ('theme', 'theme-ai-simple'),
}


def github(path):
    result = subprocess.run(['gh', 'api', path], capture_output=True, timeout=30)
    if result.returncode:
        if b'HTTP 404' in result.stderr:
            return None
        raise RuntimeError('GitHub API unavailable or rate limited')
    return json.loads(result.stdout)


def inspect(package):
    code = package['code']
    if not re.fullmatch('ocn_[a-z0-9_]+', code):
        raise ValueError('Unexpected code')
    folder, repo = SPECIAL.get(code, (code[4:], code.replace('_', '-')))
    meta = ROOT / 'ocn' / folder / (code + '.ocmod') / 'install.json'
    local = json.loads(meta.read_text(encoding='utf-8-sig'))['version']
    base = 'repos/ruOpenCart/' + repo
    info = github(base)
    if not info or info['private']:
        return 'BLOCK', local, 'private or inaccessible'
    release = github(base + '/releases/latest')
    if not release:
        return 'BLOCK', local, 'no public stable release'
    tag = release['tag_name']
    language = code == 'ocn_language_russian'
    pattern = r'\d+(?:\.\d+){3}\.RE[1-9]\d*' if language else r'v\d+\.\d+\.\d+'
    if release['draft'] or release['prerelease'] or not re.fullmatch(pattern, tag):
        return 'BLOCK', local, 'unexpected release ' + tag
    asset = next((x for x in release['assets'] if x['name'] == code + '.ocmod.zip'), None)
    digest = (asset or {}).get('digest') or ''
    if not re.fullmatch('sha256:[0-9a-f]{64}', digest):
        return 'BLOCK', local, tag + ' missing ZIP or digest'
    version = tag if language else tag[1:]
    if language and package.get('tree'):
        if version != local:
            return 'BLOCK', local, tag + ' differs from language tree'
        ref = subprocess.check_output(['git', '-C', str(meta.parents[1]), 'rev-parse', tag + '^{commit}'], text=True).strip()
        pinned = subprocess.check_output(['git', '-C', str(ROOT), 'rev-parse', 'HEAD:ocn/language'], text=True).strip()
        if ref != pinned:
            return 'BLOCK', local, tag + ' differs from pinned commit'
    elif (package.get('url'), package.get('version'), package.get('sha256')) != (
            asset['browser_download_url'], version, digest[7:]):
        return 'BLOCK', local, tag + ' check URL, version and SHA-256'
    else:
        cached = ROOT / 'ocn/re/build/packages' / asset['name']
        if cached.exists() and hashlib.sha256(cached.read_bytes()).hexdigest() != digest[7:]:
            return 'BLOCK', local, tag + ' stale cached ZIP'
    return ('REVIEW' if version != local else 'OK'), local, tag


def main():
    config = json.loads((ROOT / 'ocn/re/release.json').read_text(encoding='utf-8'))
    status = 0
    for package in config['packages']:
        try:
            state, local, detail = inspect(package)
        except (OSError, ValueError, KeyError, RuntimeError, subprocess.SubprocessError) as exc:
            state, local, detail = 'ERROR', '?', type(exc).__name__
        print(state, package['code'], local, detail, flush=True)
        status = max(status, 2 if state == 'ERROR' else int(state != 'OK'))
    return status


if __name__ == '__main__':
    raise SystemExit(main())
