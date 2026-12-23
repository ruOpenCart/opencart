"""Run from the fork root with Python 3.10+, Docker Compose, PHP (DOM + curl)."""
import io
import json
import os
from pathlib import Path
import re
import secrets
import subprocess
import sys
import tarfile
import time
import urllib.error
import urllib.parse
import urllib.request
import zipfile

HERE = Path(__file__).resolve().parent
ARCHIVE = HERE.parent / "dist/opencart-4.1.0.4.RE2-local.zip"
OVERLAY = {"upload/catalog/model/catalog/product.php", "upload/install/language/ru-ru/install/step_3.php",
           "upload/install/language/en-gb/install/step_3.php"}


def check(value, message):
    if not value:
        raise RuntimeError(message)


def files():
    stream = io.BytesIO()
    with zipfile.ZipFile(ARCHIVE) as z, tarfile.open(mode="w", fileobj=stream) as tar:
        for name in z.namelist():
            if not name.startswith("upload/") or name.endswith("/"):
                continue
            path = name.removeprefix("upload/")
            check(not path.startswith("/") and ".." not in path.split("/"), "Invalid archive")
            entry = tarfile.TarInfo(path)
            data = ((HERE.parents[2] / name).read_bytes()
                    if "--overlay" in sys.argv and name in OVERLAY else z.read(name))
            entry.size = len(data)
            entry.mtime = int(time.time())
            tar.addfile(entry, io.BytesIO(data))
    return stream.getvalue()


def run(server, archive):
    port, root = {"nginx": (4390, "/srv/store"), "ols": (4391, "/usr/local/lsws/Example/store")}[server]
    project = "re3-host-" + server + "-" + secrets.token_hex(3)
    label = "label=com.docker.compose.project=" + project
    secret = secrets.token_hex(18)
    env = dict(os.environ, TEST_SECRET=secret)
    base = f"http://localhost:{port}"

    def compose(*args, data=None, capture=False):
        return subprocess.run(["docker", "compose", "-p", project, "-f", str(HERE / "hosting.yml"), *args],
                              env=env, input=data, check=True, stdout=subprocess.PIPE if capture else None).stdout

    def web(code, data=None):
        return compose("exec", "-T", server, "sh", "-ec", code, data=data, capture=True).decode().strip()

    def http(path, data=None):
        params = urllib.parse.urlencode(data).encode() if data else None
        with urllib.request.urlopen(base + path, params, timeout=90) as response:
            check(response.geturl().startswith(base + "/"), "Unexpected redirect")
            body = response.read().decode()
            check("Fatal error" not in body and "Warning:" not in body, re.sub("<.*?>", "", body)[:300])
            return body

    try:
        compose("up", "-d", "--wait", "db", server)
        if server == "nginx":
            web("for i in $(seq 1 120); do [ -f /var/run/nginx.pid ] && break; sleep 1; done; test -f /var/run/nginx.pid")
            print(web("php84 -v | head -1"))
        else:
            print(web("/usr/local/lsws/lsphp82/bin/php -v | head -1"))
        for enabled in [0, 1]:
            if enabled:
                web(f"mv {root} {root}-disabled")
            web(f"mkdir -p {root}; cd {root}; tar xf -; touch config.php admin/config.php; chown -R nobody .", archive)
            route = "/install/index.php?route=install/step_3"
            step = http(route + "&language=ru-ru")
            switch = re.search(r'<input [^>]*id="input-seo-url"[^>]*>', step)
            check(switch and (" checked" in switch[0]) == (server == "ols"), "Unexpected default on " + server)
            check("OpenLiteSpeed" in step and "OpenLiteSpeed" in http(route + "&language=en-gb"), "Reload hint")
            prefix = f"test{enabled}_"
            data = dict(db_hostname="db", db_database="storefront", db_username="store", db_password=secret,
                        db_driver="mysqli", db_port=3306, db_prefix=prefix, db_ssl_key="", db_ssl_cert="", db_ssl_ca="",
                        username="qa", email="qa@example.org", password=secrets.token_hex(20),
                        countries="cis", demo=1, seo_url=enabled, install="ocn_seo")
            result = json.loads(http(route + ".save&language=ru-ru", data))
            check("step_4" in result.get("redirect", ""), str(result)[:200])
            sql = f"SELECT value FROM {prefix}setting WHERE " + chr(96) + "key" + chr(96) + "='config_seo_url'"
            setting = compose("exec", "-T", "db", "sh", "-c",
                              'MYSQL_PWD="$MARIADB_PASSWORD" mariadb -ustore -N storefront', data=sql.encode(), capture=True)
            check(setting.strip() == str(enabled).encode(), "Database SEO value")
            web(f"cd {root}; test {'-f' if enabled else '! -e'} .htaccess")
            print(server, enabled, "step 3, config_seo_url and .htaccess OK")
            if server == "ols" and enabled:
                try:
                    http("/iphone")
                except urllib.error.HTTPError as ex:
                    if ex.code != 404:
                        raise
                    print("OpenLiteSpeed needs a reload after .htaccess creation")
                    web("/usr/local/lsws/bin/lswsctrl restart")
                    # Old workers can still serve the previous rewrite rules during a graceful restart.
                    deadline = time.monotonic() + 30
                    while True:
                        try:
                            http("/iphone")
                            break
                        except urllib.error.HTTPError as retry:
                            if retry.code != 404 or time.monotonic() >= deadline:
                                raise
                            time.sleep(1)
            paths = ["/iphone", "/desktops"] if enabled else ["/index.php?route=product/product&product_id=40",
                                                            "/index.php?route=product/category&path=20"]
            for path in paths:
                body = http(path)
                expected = "iPhone" if "product_id=" in path or path == "/iphone" else "Настольные компьютеры"
                check(re.search(r"<h1\b", body, re.I) and expected in body, path)
            print(server, enabled, "product and category OK")
            if enabled:
                subprocess.run(["php", str(HERE / "seo-routes.php"), str(port)], check=True)
    except Exception:
        compose("logs", "--tail=12", server)
        raise
    finally:
        compose("down")
        for args in [["ps", "-a"], ["network", "ls"]]:
            check(not subprocess.check_output(["docker", *args, "--filter", label, "-q"]).strip(), "Cleanup failed")


if __name__ == "__main__":
    archive = files()
    print("Archive + reviewed working files" if "--overlay" in sys.argv else "Archive only")
    for host in [arg for arg in sys.argv[1:] if arg != "--overlay"] or ["nginx", "ols"]:
        run(host, archive)
