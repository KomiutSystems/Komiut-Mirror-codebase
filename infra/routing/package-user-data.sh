#!/usr/bin/env bash
# Produce a new gzip user-data file locally; this script never contacts AWS.
set -euo pipefail
if (( $# != 1 )); then
    printf 'Usage: package-user-data.sh OUTPUT.gz\n' >&2
    exit 1
fi
SCRIPT_DIR=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
python3 - "$SCRIPT_DIR" "$1" <<'PY'
import gzip
from pathlib import Path
import sys

source, destination = map(Path, sys.argv[1:])
names = (
    "build.sh", "boda.lua", "compose.yml", "lock.env", "smoke.sh",
    "smoke-check.py", "od-pairs.csv", "user-data.sh",
)
bundle = {}
for name in names:
    path = source / name
    if path.is_symlink() or not path.is_file():
        raise SystemExit("Missing regular routing bundle file: " + name)
    bundle[name] = path.read_bytes()

runtime = '''#!/bin/bash
set -euo pipefail
exec python3 - <<'ROUTING_BUNDLE_PY'
import os
from pathlib import Path
import subprocess
import tempfile

if os.geteuid() != 0:
    raise SystemExit("Routing first-boot user data must run as root")
bundle = ''' + repr(bundle) + '''
with tempfile.TemporaryDirectory(prefix="komiut-routing-userdata.", dir="/var/tmp") as directory:
    root = Path(directory)
    for name, content in bundle.items():
        path = root / name
        path.write_bytes(content)
        path.chmod(0o644)
    raise SystemExit(subprocess.call(["/bin/bash", str(root / "user-data.sh")]))
ROUTING_BUNDLE_PY
'''
payload = gzip.compress(runtime.encode("ascii"), compresslevel=9, mtime=0)
if len(payload) > 16384:
    raise SystemExit(f"Compressed user data is {len(payload)} bytes; EC2 allows at most 16384")
with destination.open("xb") as output:
    output.write(payload)
print(f"Wrote {destination}: {len(payload)} / 16384 bytes; supply as gzip user data at launch")
PY
