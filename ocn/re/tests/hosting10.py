"""Release acceptance, run from the root. See hosting10.md."""
import argparse
import hashlib
import json
import os
import re
import secrets
import subprocess
import time
import urllib.error
import urllib.parse
import urllib.request

import hosting
from hosting import HERE, check


def run(server, archive):
    port, root = {"nginx": (4460, "/srv/store"), "ols": (4461, "/usr/local/lsws/Example/store")}[server]
    project = "re10-host-" + server + "-" + secrets.token_hex(3)
    label = "label=com.docker.compose.project=" + project
    secret = secrets.token_hex(18)
    env = dict(os.environ, TEST_SECRET=secret)
    base = f"http://localhost:{port}"
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))

    def compose(*args, data=None, capture=False):
        return subprocess.run(["docker", "compose", "-p", project, "-f", str(HERE / "hosting10.yml"), *args],
                              env=env, input=data, check=True, stdout=subprocess.PIPE if capture else None).stdout

    def web(code, data=None):
        return compose("exec", "-T", server, "sh", "-ec", code, data=data, capture=True).decode().strip()

    def http(path, data=None):
        params = urllib.parse.urlencode(data).encode() if data else None
        # Compose publishes only IPv4. Keep localhost in Host for SEO link checks.
        request = urllib.request.Request(f"http://127.0.0.1:{port}" + path, params, {"Host": f"localhost:{port}"})
        with opener.open(request, timeout=90) as response:
            check(response.geturl().startswith((base + "/", f"http://127.0.0.1:{port}/")), "Unexpected redirect")
            body = response.read().decode()
            check("Fatal error" not in body and "Warning:" not in body, re.sub("<.*?>", "", body)[:300])
            return body

    def sql(statement):
        return compose("exec", "-T", "db", "sh", "-c",
                       'MYSQL_PWD="$MARIADB_PASSWORD" mariadb -ustore -N storefront',
                       data=statement.encode(), capture=True).decode().strip()

    print(project, port)
    try:
        compose("up", "-d", "--wait", "db", server)
        if server == "nginx":
            web("for i in $(seq 1 120); do [ -f /var/run/nginx.pid ] && break; sleep 1; done; test -f /var/run/nginx.pid")
            print(web("nginx -v 2>&1; php84 -v | head -1"))
        else:
            print(web("/usr/local/lsws/bin/openlitespeed -v | head -1; /usr/local/lsws/lsphp82/bin/php -v | head -1"))
        print("MariaDB", sql("SELECT VERSION()"))
        php = "php84" if server == "nginx" else "/usr/local/lsws/lsphp82/bin/php"
        for index, (enabled, ai) in enumerate([(0, False), (1, False), (1, True)]):
            if enabled:
                web(f"test -d {root} && test ! -e {root}-{index} && mv {root} {root}-{index}")
            web(f"mkdir -p {root}; cd {root}; tar xf -; touch config.php admin/config.php; chown -R nobody .", archive)
            route = "/install/index.php?route=install/step_3"
            step = http(route + "&language=ru-ru")
            switch = re.search(r'<input [^>]*id="input-seo-url"[^>]*>', step)
            check(switch and (" checked" in switch[0]) == (server == "ols"), "Unexpected default on " + server)
            check("OpenLiteSpeed" in step and "OpenLiteSpeed" in http(route + "&language=en-gb"), "Reload hint")
            prefix = f"test{index}_"
            data = dict(db_hostname="db", db_database="storefront", db_username="store", db_password=secret,
                        db_driver="mysqli", db_port=3306, db_prefix=prefix, db_ssl_key="", db_ssl_cert="", db_ssl_ca="",
                        username="qa", email="qa@example.org", password=secrets.token_hex(20),
                        countries="cis", demo=1, seo_url=enabled, install="ocn_seo,ocn_theme_ai_simple" if ai else "ocn_seo")
            result = json.loads(http(route + ".save&language=ru-ru", data))
            check("step_4" in result.get("redirect", ""), "Web installation did not advance to step 4")
            setting = sql(f"SELECT value FROM {prefix}setting WHERE `key`='config_seo_url'")
            check(setting == str(enabled), "Database SEO value")
            web(f"cd {root}; test {'-f' if enabled else '! -e'} .htaccess")
            print(server, "AI Simple" if ai else "Basic", enabled, "step 3, config_seo_url and .htaccess OK")
            if server == "ols" and enabled:
                # Different workers may briefly disagree about a new .htaccess.
                # A successful first request does not mean every worker loaded it.
                try:
                    http("/iphone")
                except urllib.error.HTTPError as ex:
                    if ex.code != 404:
                        raise
                    print("OpenLiteSpeed returned 404 before reload")
                web("/usr/local/lsws/bin/lswsctrl restart")
                deadline = time.monotonic() + 40
                consecutive = 0
                while consecutive < 3:
                    time.sleep(1)
                    try:
                        http("/iphone")
                        http("/desktops")
                        consecutive += 1
                    except urllib.error.HTTPError as retry:
                        if retry.code != 404 or time.monotonic() >= deadline:
                            raise
                        consecutive = 0
            paths = ["/iphone", "/desktops"] if enabled else ["/index.php?route=product/product&product_id=40",
                                                            "/index.php?route=product/category&path=20"]
            for path in paths:
                body = http(path)
                check(("extension/ocn_theme_ai_simple/catalog/view/javascript/appearance.js" in body) == ai, "Theme mismatch " + path)
                expected = "iPhone" if "product_id=" in path or path == "/iphone" else "Настольные компьютеры"
                check(re.search(r"<h1\b", body, re.I) and expected in body, path)
            print(server, enabled, "product and category OK")
            if enabled:
                subprocess.run(["php", str(HERE / "seo-routes.php"), str(port)], check=True)
            # Dispatch only the local GDPR task. No mail, currency or update requests.
            sql(f"UPDATE {prefix}cron SET status=(code='gdpr'), date_modified=DATE_SUB(NOW(), INTERVAL 10 DAY)")
            last = 0
            for _ in range(2):
                output = web(f"cd {root} && {php} cron.php")
                check(not output, "Unexpected cron output")
                heartbeat = sql(f"SELECT updated FROM {prefix}re_cron_history WHERE cron_id=0")
                check(heartbeat.isdigit() and int(heartbeat) > last, "No cron heartbeat")
                if not last:
                    time.sleep(1)
                last = int(heartbeat)
            count = sql(f"SELECT COUNT(*) FROM {prefix}cron c JOIN {prefix}re_cron_history h USING(cron_id) "
                        "WHERE code='gdpr' AND JSON_LENGTH(history)=1 "
                        "AND JSON_VALUE(history,'$[0].state')='success'")
            check(count == "1", "GDPR not dispatched exactly once")
            print(server, "cron heartbeat and single GDPR dispatch OK")
    finally:
        compose("down", "-v")
        for args in [["ps", "-a"], ["network", "ls"], ["volume", "ls"]]:
            check(not subprocess.check_output(["docker", *args, "--filter", label, "-q"]).strip(), "Cleanup failed")
        print("Cleaned", project)


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("servers", nargs="*")
    args = parser.parse_args()
    hosting.ARCHIVE = HERE.parent / "dist/opencart-4.1.0.4.RE2.zip"
    digest = hashlib.sha256(hosting.ARCHIVE.read_bytes()).hexdigest()
    check(digest == hosting.ARCHIVE.with_suffix(".zip.sha256").read_text().split()[0], "Invalid SHA-256")
    print("Release ZIP", digest)
    archive = hosting.files()
    for host in args.servers or ["nginx", "ols"]:
        run(host, archive)
