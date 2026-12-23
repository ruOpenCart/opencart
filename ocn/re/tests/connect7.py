"""Single-operator OAuth setup for the 4360 dev shop. Only run locally while configuring."""
import html
from http.server import BaseHTTPRequestHandler, HTTPServer
import json
import secrets
import subprocess
import time
from urllib.parse import parse_qs, urlsplit

HOST = '127.0.0.1:4367'
WORKER = 're-fix-4360-backup-worker-1'


def worker(payload):
    run = subprocess.run(['docker', 'exec', '-i', '-u', 'www-data', WORKER, 'php', '/opt/re-backup/connect.php'],
                         input=json.dumps(payload).encode(), capture_output=True, timeout=40, check=True)
    return run.stdout.decode().strip()


class LocalForm(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def setup(self):
        super().setup()
        self.connection.settimeout(8)

    def page(self, contents, status=200):
        self.send_response(status)
        self.send_header('Content-Type', 'text/html; charset=utf-8')
        self.send_header('Cache-Control', 'no-store')
        self.send_header('Referrer-Policy', 'same-origin')
        self.send_header('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'")
        self.send_header('Set-Cookie', 'ocn_backup_connect=' + self.server.csrf + '; HttpOnly; SameSite=Strict; Path=/')
        self.end_headers()
        start = """<!doctype html><html lang=ru><meta charset=utf-8><title>OCN Backup · Подключение Яндекс Диска</title>
        <style>body{background:#f3f6fb;color:#172b42;font:17px/1.5 system-ui;margin:0}
        main{max-width:540px;margin:6vh auto;background:white;padding:36px;border-radius:18px;box-shadow:0 8px 32px #11305414}
        strong{font-size:14px;color:#14649a}h1{font-size:28px;line-height:1.2}label{display:block;margin:16px 0}
        input{display:block;margin-top:6px;border:1px solid #a8bbcd;border-radius:8px;width:100%;padding:12px;box-sizing:border-box}
        button,a{font:inherit;border:0;cursor:pointer;background:#075998;color:white;padding:11px 18px;border-radius:9px;display:inline-block;text-decoration:none}
        small{color:#4e6073;display:block;margin-top:16px}</style><main><strong>OCN BACKUP · RE2 · ЛОКАЛЬНЫЙ СТЕНД</strong>
        <h1>Подключение Яндекс Диска</h1>"""
        self.wfile.write((start + contents + '</main></html>').encode())

    def do_GET(self):
        if self.headers.get('Host') != HOST or self.path != '/':
            return self.send_error(404)
        self.page("""<p>В карточке приложения <b>OCN Backup RE2 4360</b> скопируйте два значения. Разрешите доступ только к папке приложения.</p>
        <form method=post autocomplete=off><label>ClientID<input name=id type=password required autocomplete=new-password></label>
        <label>Client secret<input name=secret type=password required autocomplete=new-password></label>
        <button>Подготовить подключение</button></form><small>Данные передаются локальному обработчику на этом компьютере. Не отправляйте их в чат.</small>""")

    def do_POST(self):
        if (self.path != '/' or self.headers.get('Host') != HOST or self.headers.get('Origin') != 'http://' + HOST
                or 'ocn_backup_connect=' + self.server.csrf not in self.headers.get('Cookie', '').split('; ')
                or self.headers.get_content_type() != 'application/x-www-form-urlencoded'):
            return self.page('<p>Браузер не подтвердил источник запроса. Откройте форму заново в этом же браузере.</p><a href="/">Начать заново</a>', 403)
        try:
            length = int(self.headers['Content-Length'])
            if not 0 < length < 4096:
                return self.send_error(400)
            form = {k: v[0].strip() for k, v in parse_qs(self.rfile.read(length).decode()).items()}
            if 'code' in form:
                state, self.server.state = self.server.state, None
                if not state or worker(dict(code=form['code'], state=state)) != 'OK':
                    raise ValueError()
                self.server.finished = True
                self.page('<p>Авторизация завершена. Можно закрыть эту вкладку и вернуться в чат.</p>')
                return
            url = worker(dict(id=form['id'], secret=form['secret']))
            parts = urlsplit(url)
            params = parse_qs(parts.query)
            if (parts.scheme, parts.netloc, parts.path, params['scope']) != ('https', 'oauth.yandex.ru', '/authorize', ['cloud_api:disk.app_folder']):
                raise ValueError()
            self.server.state = params['state'][0]
            self.page('<p>Разрешите Яндексу доступ только к папке приложения. Вернитесь сюда с кодом подтверждения в течение 10 минут.</p>'
                      '<a target="_blank" rel="noopener noreferrer" href="' + html.escape(url, quote=True) + '">Открыть Яндекс OAuth</a>'
                      '<form method=post autocomplete=off><label>Код подтверждения<input type=password name=code required autocomplete=off></label>'
                      '<button>Подключить Диск</button></form>')
        except Exception:
            self.page('<p>Подключение не завершено. Проверьте реквизиты и срок действия кода.</p><a href="/">Начать заново</a>')


if __name__ == '__main__':
    with HTTPServer(('127.0.0.1', 4367), LocalForm) as server:
        server.finished, server.state = False, None
        server.csrf = secrets.token_urlsafe(32)
        server.timeout = 2
        end = time.monotonic() + 1800
        print('http://' + HOST + '/', flush=True)
        while not server.finished and time.monotonic() < end:
            server.handle_request()
