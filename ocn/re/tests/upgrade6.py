"""Exercise the RE1 bridge and the integrity report on a disposable site.

Set RE_UPGRADE_TEST=1 and OCN_QA_USER/OCN_QA_PASS for the disposable CLI
installer's admin. Requires PHP CLI with DOM, curl and ZIP, Docker and Python.
"""
import hashlib
import json
import os
from pathlib import Path
import secrets
import socket
import subprocess
import sys
import tempfile
import zipfile


def run(*cmd, body=None):
    result = subprocess.run(cmd, input=body, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    output = result.stdout.decode("utf-8", "replace")
    if result.returncode:
        # Never print login forms, cookies, URLs or Docker environment values.
        for line in output.splitlines()[-10:]:
            if not any(s in line.lower() for s in ("token", "password", "cookie", "admin /", "login", "http://")):
                print(line[:250])
        raise RuntimeError(f"{Path(cmd[0]).name} exited {result.returncode}")
    return output


def main():
    if not __debug__ or os.getenv("RE_UPGRADE_TEST") != "1" or not all(
        os.getenv(k) for k in ("OCN_QA_USER", "OCN_QA_PASS")
    ):
        raise SystemExit("Disposable test only, set RE_UPGRADE_TEST and fixture credentials")
    re = Path(__file__).resolve().parents[1]
    original = re / "dist/opencart-4.1.0.4.RE1.zip"
    assert hashlib.sha256(original.read_bytes()).hexdigest() == "7eff40765a1a3a764a9a9fb0a8d4402f7fda778d5a847164c0f035cc1c9ff5fb"
    package = re.parent / "updater/dist/ocn_updater.ocmod.zip"
    package_bytes = package.read_bytes()
    digest = hashlib.sha256(package_bytes).hexdigest()
    assert digest == package.with_suffix(".zip.sha256").read_text().split()[0]
    for port in (4394, 4395):
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", port))

    name = "re6-up-" + secrets.token_hex(6)
    label = "label=com.docker.compose.project=" + name
    dc = ["docker", "compose", "-p", name, "-f", re / "install-test/compose.yml"]
    build = re / "build"
    build.mkdir(exist_ok=True)
    with tempfile.TemporaryDirectory(dir=build, prefix="qa6-") as temp:
        # Reuse stage 3's real HTTP requests and complete database comparisons.
        # Rebase its fixture paths and add a first dashboard visit in this isolated copy.
        base = Path(temp)
        auth = base / "db.yml"
        auth.write_text("services:\n  db:\n    environment:\n      MYSQL_ROOT_PASSWORD: ${OCN_QA_DB_PASS}\n", encoding="utf-8")
        dc.extend(["-f", auth])
        os.environ["OCN_QA_DB_PASS"] = secrets.token_hex(12)
        target = base / "re/build" / name
        tests = base / "re/tests"
        tests.mkdir(parents=True)
        local = base / "updater/dist/ocn_updater.ocmod.zip"
        local.parent.mkdir(parents=True)
        local.write_bytes(package_bytes)
        with zipfile.ZipFile(local) as archive:
            print("Updater", json.loads(archive.read("install.json"))["version"], digest)
        for file in ("upgrade3-state.py", "upgrade3.php"):
            script = (re / "tests" / file).read_text(encoding="utf-8")
            if file.endswith(".php"):
                script = script.replace("'slider', 'keep'", "'dashboard', 'slider', 'keep'")
                script = script.replace("if ($action === 'slider') {", """if ($action === 'dashboard') {
        request('common/dashboard', [], null, 302);
        request('common/dashboard');
        exit;
    }
    if ($action === 'slider') {""")
            (tests / file).write_text(script.replace("re3-up-4394", name), encoding="utf-8")

        def state(stage):
            output = run(sys.executable, "-B", tests / "upgrade3-state.py", stage)
            print(output.strip())

        def admin(action):
            output = run("php", tests / "upgrade3.php", "4394", action)
            print(action, "OK", *[s for s in output.splitlines() if s.startswith("actions:")])

        def check_files():
            script = (re / "tests/upgrade6.php").read_bytes()
            print(run(*dc, "exec", "-T", "-e", "RE_UPGRADE_TEST=1", "web", "php", body=script).strip())

        # Bind the stock installer's isolated site to the harness directory.
        # Use its own script tree, leaving the earlier re3-up-4394 fixture alone.
        os.environ.update(RE_TEST_DIR=str(target), RE_TEST_PORT="4394", RE_TEST_DB_PORT="4395",
                          RE_TEST_PHP="8.1.34", RE_TEST_DB_IMAGE="mysql:8.4.13")
        assert not run("docker", "ps", "-aq", "--filter", label).strip()
        try:
            target.mkdir(parents=True)
            with zipfile.ZipFile(original) as archive:
                archive.extractall(target)
            run(*dc, "up", "-d", "--no-build", "--pull", "never", "--wait")
            # Same CLI options as install-test.php, with one-off fixture credentials.
            run(*dc, "exec", "-T", "-e", "OCN_QA_USER", "-e", "OCN_QA_PASS", "-e", "OCN_QA_DB_PASS", "web", "sh", "-ec", """
                cp config-dist.php config.php
                cp admin/config-dist.php admin/config.php
                php install/cli_install.php install --username "$OCN_QA_USER" --password "$OCN_QA_PASS" \\
                  --email qa@example.invalid --http_server http://localhost:4394/ --language ru-ru \\
                  --db_driver mysqli --db_hostname db --db_username root --db_password "$OCN_QA_DB_PASS" \\
                  --db_database opencart --db_port 3306 --db_prefix oc_ --countries cis --demo 1 --seo_url 1 --install all
                chown -R www-data:www-data system/storage image extension
            """)
            # Complete RE's first-login installer before taking the seed snapshot.
            admin("dashboard")
            state("seed")
            admin("install")
            state("baseline")
            admin("apply")
            state("applied")
            check_files()
            admin("rollback")
            state("rolled")
            assert not (target / "upload/system/ocn-integrity.json").exists()
            admin("apply")
            check_files()
        finally:
            run(*dc, "down", "-v")
            assert not run("docker", "ps", "-aq", "--filter", label).strip()
            assert not run("docker", "network", "ls", "-q", "--filter", label).strip()
            print("Cleaned", name)


if __name__ == "__main__":
    main()
