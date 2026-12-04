#!/usr/bin/env python3
"""Round-trip first-boot packaging without running the infrastructure bootstrap."""

import ast
import gzip
import os
from pathlib import Path
import shlex
import shutil
import subprocess
import tempfile
import unittest


REPO = Path(__file__).resolve().parents[3]
NAMES = {
    "build.sh", "boda.lua", "compose.yml", "lock.env", "smoke.sh",
    "smoke-check.py", "od-pairs.csv", "user-data.sh",
}


class PackageUserDataTest(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory(prefix="routing-package-test-")
        self.addCleanup(self.temporary.cleanup)
        self.directory = Path(self.temporary.name)
        self.source = self.directory / "source"
        self.source.mkdir()
        for name in NAMES | {"package-user-data.sh"}:
            shutil.copyfile(REPO / "infra/routing" / name, self.source / name)
        self.output = self.directory / "user-data.gz"

    def package(self):
        return subprocess.run(
            ["bash", str(self.source / "package-user-data.sh"), str(self.output)],
            capture_output=True, text=True, timeout=10,
        )

    def test_round_trip_exact_bundle_in_launch_limit(self):
        result = self.package()
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        payload = self.output.read_bytes()
        self.assertLessEqual(len(payload), 16384)
        runtime = gzip.decompress(payload).decode("ascii")
        self.assertTrue(runtime.startswith("#!/bin/bash\n"))
        shell_check = subprocess.run(["bash", "-n"], input=runtime, text=True, capture_output=True, timeout=10)
        self.assertEqual(0, shell_check.returncode, shell_check.stderr)
        python = runtime.split("<<'ROUTING_BUNDLE_PY'\n", 1)[1].rsplit("ROUTING_BUNDLE_PY\n", 1)[0]
        tree = ast.parse(python)
        assignment = next(node for node in tree.body if isinstance(node, ast.Assign) and node.targets[0].id == "bundle")
        bundle = ast.literal_eval(assignment.value)
        self.assertEqual(NAMES, set(bundle))
        extracted = self.directory / "extracted"
        extracted.mkdir()
        for name, content in bundle.items():
            path = extracted / name
            path.write_bytes(content)
            self.assertEqual((self.source / name).read_bytes(), path.read_bytes(), name)
        self.output.unlink()
        self.assertEqual(0, self.package().returncode)
        self.assertEqual(payload, self.output.read_bytes())

    def test_does_not_replace_existing_output(self):
        self.output.write_bytes(b"preserve existing artifact")
        self.assertNotEqual(0, self.package().returncode)
        self.assertEqual(b"preserve existing artifact", self.output.read_bytes())

    @unittest.skipUnless(hasattr(os, "geteuid") and os.geteuid() == 0, "first-boot runtime requires root")
    def test_runtime_extracts_bundle_and_propagates_bootstrap_failure(self):
        marker = self.directory / "copied-build.sh"
        staged = self.directory / "staged-directory"
        (self.source / "user-data.sh").write_text(
            '#!/bin/bash\nset -euo pipefail\n'
            'directory=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)\n'
            f'cp -- "$directory/build.sh" {shlex.quote(str(marker))}\n'
            f'printf "%s" "$directory" > {shlex.quote(str(staged))}\n'
            'exit 7\n'
        )
        self.assertEqual(0, self.package().returncode)
        runtime = gzip.decompress(self.output.read_bytes()).decode("ascii")
        result = subprocess.run(["bash"], input=runtime, text=True, capture_output=True, timeout=10)
        self.assertEqual(7, result.returncode, result.stdout + result.stderr)
        self.assertEqual((self.source / "build.sh").read_bytes(), marker.read_bytes())
        self.assertFalse(Path(staged.read_text()).exists(), "Temporary bundle was not cleaned up")

    def test_missing_bundle_file_fails_without_output(self):
        (self.source / "smoke.sh").unlink()
        result = self.package()
        self.assertNotEqual(0, result.returncode)
        self.assertIn("Missing regular routing bundle file: smoke.sh", result.stderr)
        self.assertFalse(self.output.exists())

    def test_oversize_bundle_fails_without_output(self):
        # Deterministic incompressible bytes exercise the limit before writing an artifact.
        import random
        random_bytes = random.Random(42).randbytes(32768)
        (self.source / "boda.lua").write_bytes(random_bytes)
        result = self.package()
        self.assertNotEqual(0, result.returncode)
        self.assertIn("EC2 allows at most 16384", result.stderr)
        self.assertFalse(self.output.exists())


if __name__ == "__main__":
    unittest.main()
