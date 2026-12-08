#!/usr/bin/env bash
# Produce the gzip first-boot script locally (user data, or SSM when over 16 KB); never contacts AWS.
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
    "boda.lua", "od-pairs.csv", "smoke-check.py", "lock.env",
    "build.sh", "smoke.sh", "user-data.sh", "compose.yml",
)
bundle = {}
for name in names:
    path = source / name
    if path.is_symlink() or not path.is_file():
        raise SystemExit("Missing regular routing bundle file: " + name)
    bundle[name] = path.read_bytes()

def literal(content):
    # Raw multiline literals compress better than escaped newlines in repr().
    if content.isascii() and b"\r" not in content and b"\0" not in content and content.endswith(b"\n"):
        text = content.decode("ascii")
        for delimiter in ('"""', "'''"):
            if delimiter not in text:
                return "rb" + delimiter + text + delimiter
    return repr(content)

bundle_literal = "{\n" + ",\n".join(
    repr(name) + ": " + literal(content) for name, content in bundle.items()
) + "\n}"

runtime = '''#!/bin/bash
set -euo pipefail
exec python3 - <<'ROUTING_BUNDLE_PY'
import os
from pathlib import Path
import subprocess
import tempfile

if os.geteuid() != 0:
    raise SystemExit("Routing first-boot user data must run as root")
bundle = ''' + bundle_literal + '''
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
with destination.open("xb") as output:
    output.write(payload)
if len(payload) > 16384:
    # Too big for user data (16 KB): launch without it and run the unzipped script as root over SSM.
    print(f"Wrote {destination}: {len(payload)} bytes, over the 16384 user data limit; run it over SSM after launch")
else:
    print(f"Wrote {destination}: {len(payload)} / 16384 bytes; supply as gzip user data at launch")
PY
