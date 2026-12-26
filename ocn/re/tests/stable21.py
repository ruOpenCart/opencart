"""Test all 21 local candidates and rollback inside an isolated RE1 shop."""
import hashlib
import json
import os
from pathlib import Path
import secrets
import shutil
import subprocess
import tempfile
from zipfile import ZipFile

HERE = Path(__file__).resolve().parent
NAMES = """privacy currency_cbr captcha_yandex metrika yml cdek pochta security
wall popular slider benefits collections footer menu_builder feedback quick_order search
promotions filters restock""".split()


def stage(directory):
    shutil.copyfile(HERE / "stable21.php", directory / "test.php")
    for version in ("1.0.1", "1.0.1-beta.2"):
        (directory / version).mkdir()
        for name in NAMES:
            code = "ocn_" + name
            package = HERE.parents[1] / name / "dist" / version / (code + ".ocmod.zip")
            digest = hashlib.sha256(package.read_bytes()).hexdigest()
            if digest != Path(str(package) + ".sha256").read_text().split()[0]:
                raise ValueError(f"Hash mismatch: {package}")
            with ZipFile(package) as archive:
                meta = json.loads(archive.read("install.json"))
                if meta["version"] != version or meta["code"] != code:
                    raise ValueError(f"Unexpected metadata: {package}")
            shutil.copyfile(package, directory / version / package.name)


def main():
    project = "re-stable21-" + secrets.token_hex(6)
    env = dict(os.environ, RE6_SECRET=secrets.token_hex(8))
    # Reuse the internal-only, portless RE1 fixture. Mount only verified ZIPs and the test.
    with tempfile.TemporaryDirectory(dir=HERE.parent / "build") as work:
        directory = Path(work)
        stage(directory)
        override = directory / "compose.json"
        mount = {"type": "bind", "source": directory.as_posix(), "target": "/fixtures", "read_only": True}
        override.write_text(json.dumps({"services": {"shop": {"volumes": [mount]}}}))
        cmd = ["docker", "compose", "-p", project, "-f", str(HERE / "stable-upgrade.yml"), "-f", str(override)]

        def compose(*args):
            subprocess.run(cmd + list(args), env=env, check=True, timeout=420)

        try:
            compose("up", "-d", "--wait", "--pull", "never", "shop")
            compose("exec", "-T", "--user", "www-data", "shop", "php", "-d", "auto_prepend_file=", "/fixtures/test.php")
        finally:
            compose("down", "--volumes")
            for args in (["ps", "-aq"], ["network", "ls", "-q"]):
                if subprocess.check_output(["docker", *args, "--filter", "label=com.docker.compose.project=" + project]).strip():
                    raise RuntimeError("Cleanup incomplete: " + project)
            print("Cleaned", project)


if __name__ == "__main__":
    main()
