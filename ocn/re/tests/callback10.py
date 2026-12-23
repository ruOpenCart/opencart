"""Temporary localhost return page for RE2 tests. No storage, forwarding or request logs."""
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from time import monotonic

PAGE = """<!doctype html><html lang="ru"><meta charset="utf-8">
<title>OCN Backup</title>
<h1>OCN Backup</h1><p>Вернитесь в админку и вставьте адрес в поле «Полный адрес после подтверждения». Не пересылайте его другим людям.</p>
<button disabled>Скопировать адрес</button><p role="status"></p>
<script>
let answer = location.href;
history.replaceState(null, '', '/callback');
const btn = document.querySelector('button');
const statusLine = document.querySelector('[role=status]');
function expire() {
  answer = '';
  btn.disabled = true;
  statusLine.textContent = 'Повторите подключение из админки.';
}
function valid(url) {
  const p = new URL(url).searchParams;
  return url.length <= 8192 && !url.includes('#') && !p.has('error')
    && p.getAll('code').length === 1 && /^[!-~]+$/.test(p.get('code'))
    && p.getAll('state').length === 1 && /^[a-f0-9]{64}$/.test(p.get('state'));
}
if (valid(answer)) {
  btn.disabled = false;
  btn.onclick = async () => {
    try {
      await navigator.clipboard.writeText(answer);
      if (answer) statusLine.textContent = 'Скопировано';
    } catch {
      if (answer) statusLine.textContent = 'Разрешите копирование в браузере и попробуйте ещё раз.';
    }
  };
  setTimeout(expire, 600000);
  addEventListener('pagehide', expire);
} else expire();
</script></html>""".encode()


class ReturnPage(BaseHTTPRequestHandler):
    timeout = 5

    def log_message(self, *args):
        pass

    def do_GET(self):
        if (self.headers.get("Host") != "localhost:4387" or len(self.path) > 8192
                or self.path.partition("?")[0] != "/callback"):
            self.send_error(404)
            return
        self.send_response(200)
        self.send_header('Content-Type', 'text/html; charset=utf-8')
        self.send_header('Cache-Control', 'no-store')
        self.send_header('Referrer-Policy', 'no-referrer')
        self.send_header('Content-Security-Policy', "default-src 'none'; script-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'")
        self.end_headers()
        self.wfile.write(PAGE)


if __name__ == '__main__':
    with ThreadingHTTPServer(('127.0.0.1', 4387), ReturnPage) as server:
        server.timeout = 2
        end = monotonic() + 1200
        while monotonic() < end:
            server.handle_request()
