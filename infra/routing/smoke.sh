#!/usr/bin/env bash
set -euo pipefail

if (( $# > 2 )); then
    printf '%s\n' 'FAIL input: usage: smoke.sh [HTTP_BASE_URL] [OD_PAIRS_CSV]'
    exit 1
fi

script_dir="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
exec python3 "$script_dir/smoke-check.py" "${1:-http://127.0.0.1:5001}" "${2:-$script_dir/od-pairs.csv}"
