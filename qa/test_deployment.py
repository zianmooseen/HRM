import os
from pathlib import Path
import stat
import subprocess
import sys
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[1]


@unittest.skipUnless(sys.platform.startswith("linux"), "Deployment file permissions are verified on Linux.")
class DeploymentPermissionsTest(unittest.TestCase):
    def test_composer_dependencies_are_group_readable_before_maintenance(self):
        self.check_preflight("staging", 73)

    def test_production_requires_private_storage_before_maintenance(self):
        self.check_preflight("production", 75)

    def check_preflight(self, target, expected_exit):
        with tempfile.TemporaryDirectory() as workspace:
            root = Path(workspace)
            sha = "a" * 40
            release = root / "releases" / f"{sha}-1-1"
            backend = release / "backend"
            backend.mkdir(parents=True)
            (backend / "composer.lock").touch()
            (release / "RELEASE_SHA").write_text(sha)
            frontend = release / "frontend/.output/server"
            frontend.mkdir(parents=True)
            (frontend / "index.mjs").touch()
            shared = root / "shared"
            (shared / "backend-storage").mkdir(parents=True)
            (shared / "deployment-target").write_text(target)
            settings = shared / "backend.env"
            settings.touch(mode=0o600)

            commands = root / "bin"
            commands.mkdir()
            shims = {
                "realpath": '#!/usr/bin/env python3\nfrom pathlib import Path\nimport sys\nprint(Path(sys.argv[-1]).resolve(strict=True))\n',
                "flock": "#!/bin/sh\nexit 0\n",
                "composer": """#!/bin/sh
set -e
mkdir -p -m 0700 vendor/example
touch vendor/example/dependency.php
chmod 0600 vendor/example/dependency.php
""",
                "php": """#!/bin/sh
case "$2" in
    config:deployment-preflight|cache:preflight) exit 0 ;;
    schema:preflight)
        if [ "$QA_DEPLOY_TARGET" = "staging" ]; then exit 73; fi
        exit 0 ;;
    storage:preflight) exit 75 ;;
    *) exit 74 ;;
esac
""",
            }
            for name, source in shims.items():
                executable = commands / name
                executable.write_text(source)
                executable.chmod(0o700)

            result = subprocess.run(
                [
                    "bash", str(ROOT / "scripts/deploy-production.sh"), str(root),
                    str(release), target, "frontend", "php-fpm", "nginx",
                    "https://staging.example.test", "https://staging.example.test",
                ],
                env={**os.environ, "PATH": f"{commands}:{os.environ['PATH']}", "QA_DEPLOY_TARGET": target},
                capture_output=True, text=True, timeout=15, check=False,
            )
            self.assertEqual(result.returncode, expected_exit, result.stderr)
            self.assertEqual(stat.S_IMODE((backend / "vendor/example/dependency.php").stat().st_mode), 0o640)
            self.assertTrue((backend / "vendor/example").stat().st_mode & stat.S_IXGRP)
            self.assertTrue((backend / "bootstrap/cache").stat().st_mode & stat.S_ISGID)
            self.assertEqual(stat.S_IMODE(settings.stat().st_mode), 0o600)
            self.assertFalse((root / "current").exists())
