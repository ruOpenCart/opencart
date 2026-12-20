"""Local only. Run python ocn/re/tests/mail.py [path/to/upload]."""
from email.parser import BytesParser
from email.policy import default
from pathlib import Path
import socket
import subprocess
import sys

ROOT = Path(sys.argv[1]).resolve() if len(sys.argv) > 1 else Path(__file__).resolve().parents[3] / 'upload'
SUBJECT = 'Заказ № 123'
TEXT = 'Спасибо за заказ. Цена 1 250 ₽.'
HTML = '<p>' + TEXT + '</p>'
FROM = 'store@example.invalid'
TO = 'buyer@example.invalid'
CLIENT = r'''
namespace Opencart\System\Library\Mail;
// Intercept PHP mail() in the adaptor namespace. No MTA is invoked.
function mail($to, $subject, $body, $headers, ...$extra) {
    echo "To: " . $to . "\r\nSubject: " . $subject . "\r\n" . $headers . $body;
    return true;
}
require 'system/library/mail.php';
require 'system/library/mail/smtp.php';
require 'system/library/mail/mail.php';
putenv('SERVER_NAME=localhost');
$m = new \Opencart\System\Library\Mail($argv[1], [
    'smtp_hostname'=>'127.0.0.1', 'smtp_port'=>(int)$argv[2], 'smtp_timeout'=>5,
    'smtp_username'=>'local-fixture', 'smtp_password'=>bin2hex(random_bytes(12))
]);
$m->setFrom('store@example.invalid');
$m->setSender('Магазин');
$m->setReplyTo('support@example.invalid');
$m->setTo('buyer@example.invalid');
$m->setSubject('Заказ № 123');
$m->setText('Спасибо за заказ. Цена 1 250 ₽.');
if ($argv[3]) $m->setHtml('<p>Спасибо за заказ. Цена 1 250 ₽.</p>');
exit($m->send() ? 0 : 1);
'''


def check(data, html):
    msg = BytesParser(policy=default).parsebytes(data)
    assert not msg.defects, msg.defects
    assert msg['From'].addresses[0].addr_spec == FROM
    assert msg['To'].addresses[0].addr_spec == TO
    assert msg['Reply-To'].addresses[0].addr_spec == 'support@example.invalid'
    assert str(msg['Subject']) == SUBJECT
    parts = [part for part in msg.walk() if not part.is_multipart()]
    assert len(parts) == 1 + html
    for part, expected in zip(parts, [TEXT, HTML]):
        assert part['Content-Transfer-Encoding'] == 'base64'
        assert part.get_content_charset() == 'utf-8'
        assert part.get_content() == expected


def capture(conn):
    conn.settimeout(6)
    stream = conn.makefile('rb')
    conn.sendall(b'220 localhost ready\r\n')
    for prefix, reply in [
        (b'EHLO ', b'250 localhost'), (b'AUTH LOGIN', b'334 user'),
        (None, b'334 password'), (None, b'235 success'),
        (b'MAIL FROM:', b'250 ok'), (b'RCPT TO:', b'250 ok'), (b'DATA', b'354 go')
    ]:
        line = stream.readline(1024).rstrip()
        assert line and (prefix is None or line.startswith(prefix))
        if prefix == b'MAIL FROM:':
            assert line.split(b':', 1)[1].strip() == f'<{FROM}>'.encode()
        if prefix == b'RCPT TO:':
            assert line.split(b':', 1)[1].strip() == f'<{TO}>'.encode()
        conn.sendall(reply + b'\r\n')
    lines = []
    while True:
        line = stream.readline(1001)
        assert line and line.endswith(b'\r\n') and len(line) <= 1000
        if line == b'.\r\n':
            break
        lines.append(line)
    conn.sendall(b'250 saved\r\n')
    return b''.join(lines)


if __name__ == '__main__':
    if not __debug__:
        raise SystemExit('Run without -O')
    with socket.socket() as server:
        server.bind(('127.0.0.1', 0))
        server.listen()
        server.settimeout(8)
        for html in [0, 1]:
            args = ['php', '-r', CLIENT, 'smtp', str(server.getsockname()[1]), str(html)]
            with subprocess.Popen(args, cwd=ROOT, stdout=subprocess.PIPE) as client:
                with server.accept()[0] as conn:
                    data = capture(conn)
                assert client.wait(timeout=6) == 0
                check(data, html)
            args[3] = 'mail'
            check(subprocess.check_output(args, cwd=ROOT, timeout=6), html)
    print('OK: SMTP envelope, UTF-8 headers, Reply-To and base64 text/HTML via both adaptors')
