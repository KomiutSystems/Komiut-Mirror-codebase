#!/usr/bin/env bash
set -euo pipefail
umask 022

SCRIPT_DIR=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
for tool in curl docker flock md5sum mktemp osmium python3 realpath; do
    command -v "$tool" >/dev/null || { printf 'Missing prerequisite: %s\n' "$tool" >&2; exit 1; }
done
docker compose version >/dev/null
# shellcheck source=lock.env
source "$SCRIPT_DIR/lock.env"
[[ "$OSRM_IMAGE" =~ ^ghcr\.io/project-osrm/osrm-backend(:[a-zA-Z0-9._-]+)?@sha256:[a-f0-9]{64}$ ]] || {
    printf 'lock.env must pin the official OSRM image by digest.\n' >&2
    exit 1
}

mkdir -p -- "${OSRM_ROOT:-/srv/osrm}"
OSRM_ROOT=$(realpath -e -- "${OSRM_ROOT:-/srv/osrm}")
[[ "$OSRM_ROOT" != / && "$OSRM_ROOT" != *','* && "$OSRM_ROOT" != *$'\n'* ]] || {
    printf 'OSRM_ROOT must be a dedicated directory without commas or newlines.\n' >&2
    exit 1
}
export OSRM_ROOT OSRM_IMAGE
python3 - "$OSRM_ROOT" <<'PY'
import pathlib, stat, sys
root = pathlib.Path(sys.argv[1])
metadata = root.stat()
shift = 6 if metadata.st_uid == 65534 else 3 if metadata.st_gid == 65534 else 0
if (stat.S_IMODE(metadata.st_mode) >> shift) & 5 != 5:
    raise SystemExit("OSRM_ROOT must be readable and traversable by UID/GID 65534; existing permissions were not changed")
PY
exec 9>"$OSRM_ROOT/.build.lock"
flock -n 9 || { printf 'Another routing build is running.\n' >&2; exit 1; }

threads=${OSRM_BUILD_THREADS:-2}
[[ "$threads" =~ ^[1-9][0-9]*$ ]] || { printf 'OSRM_BUILD_THREADS must be positive.\n' >&2; exit 1; }
compose=(docker compose --project-name komiut-routing --project-directory "$SCRIPT_DIR" --env-file "$SCRIPT_DIR/lock.env" -f "$SCRIPT_DIR/compose.yml")
build=''
candidate=''
switched=0
complete=0
previous=''

check_build_path() {
    local resolved
    [[ -d "$1" && ! -L "$1" ]] || return 1
    resolved=$(realpath -e -- "$1") || return 1
    [[ "${resolved%/*}" == "$OSRM_ROOT" && "${resolved##*/}" =~ ^build-[0-9]{8}-[0-9]{6}-[0-9]+$ ]]
}

switch_current() {
    local target=$1 temporary
    check_build_path "$target" || { printf 'Refusing unsafe current target: %s\n' "$target" >&2; return 1; }
    temporary=$(mktemp -d "$OSRM_ROOT/.current-XXXXXX") || return 1
    if ! ln -s -- "${target##*/}" "$temporary/link" || ! mv -Tf -- "$temporary/link" "$OSRM_ROOT/current"; then
        if [[ -L "$temporary/link" ]]; then unlink "$temporary/link"; fi
        rmdir -- "$temporary"
        return 1
    fi
    rmdir -- "$temporary"
}

cleanup() {
    local status=$?
    trap - EXIT
    if [[ -n "$candidate" ]]; then
        docker rm -f "$candidate" >/dev/null 2>&1 || true
    fi
    if (( switched && ! complete )); then
        printf 'Activation failed; restoring the previous routing build.\n' >&2
        if [[ -n "$previous" ]]; then
            if switch_current "$previous" && "${compose[@]}" up -d --force-recreate osrm; then
                printf 'Previous routing build restored: %s\n' "$previous" >&2
            else
                printf 'ROLLBACK FAILED: inspect the routing service before retrying.\n' >&2
            fi
        else
            "${compose[@]}" stop osrm >/dev/null 2>&1 || true
            if [[ -L "$OSRM_ROOT/current" ]]; then unlink "$OSRM_ROOT/current"; fi
        fi
    fi
    if (( ! complete )) && [[ -n "$build" ]] && check_build_path "$build"; then
        # Never remove a directory still selected after an unsuccessful rollback.
        if [[ "$(realpath -e -- "$OSRM_ROOT/current" 2>/dev/null || true)" != "$build" ]]; then
            rm -rf -- "$build"
        fi
    fi
    exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

if [[ -e "$OSRM_ROOT/current" || -L "$OSRM_ROOT/current" ]]; then
    [[ -L "$OSRM_ROOT/current" ]] || { printf 'current must be a symlink.\n' >&2; exit 1; }
    previous=$(realpath -e -- "$OSRM_ROOT/current")
    check_build_path "$previous" || { printf 'current points outside a managed build directory.\n' >&2; exit 1; }
    # Builds before the Kenya switch were named nairobi.osrm*; link them so compose can roll back to one.
    for old in "$previous"/nairobi.osrm*; do
        [[ -f $old && ! -L $old ]] || continue
        new="$previous/routing.osrm${old##*/nairobi.osrm}"
        [[ -e $new ]] || ln -- "$old" "$new"
    done
fi

mkdir -p -- "$OSRM_ROOT/downloads"
# Geofabrik redirects through HTTP URLs; HSTS upgrades this host before redirect validation.
hsts="$OSRM_ROOT/downloads/geofabrik.hsts"
printf 'download.geofabrik.de "%s"\n' "$(date -u -d '+1 day' '+%Y%m%d %H:%M:%S')" >"$hsts"
source_url=https://download.geofabrik.de/africa/kenya-latest.osm.pbf
source_pbf="$OSRM_ROOT/downloads/kenya-latest.osm.pbf"
curl --fail --retry 3 --location --proto '=https' --proto-redir '=https' --hsts "$hsts" --connect-timeout 15 --max-time 120 \
    "$source_url.md5" -o "$source_pbf.md5"
expected=$(python3 - "$source_pbf.md5" <<'PY'
import pathlib, re, sys
tokens = pathlib.Path(sys.argv[1]).read_text(encoding="ascii").split()
if not tokens or not re.fullmatch(r"[a-fA-F0-9]{32}", tokens[0]):
    raise SystemExit("Invalid Geofabrik MD5 file")
print(tokens[0].lower())
PY
)
actual=''
if [[ -f "$source_pbf" ]]; then
    actual=$(md5sum -- "$source_pbf")
    actual=${actual%% *}
fi
if [[ "$actual" != "$expected" ]]; then
    curl --fail --retry 3 --location --proto '=https' --proto-redir '=https' --hsts "$hsts" --connect-timeout 15 --max-time 3600 \
        "$source_url" -o "$source_pbf.part"
    if ! printf '%s  %s\n' "$expected" "$source_pbf.part" | md5sum --check --status; then
        printf 'Kenya extract checksum failed; the active build is unchanged.\n' >&2
        exit 1
    fi
    mv -f -- "$source_pbf.part" "$source_pbf"
fi
printf 'Verified Kenya extract MD5: %s\n' "$expected"

build="$OSRM_ROOT/build-$(date -u +%Y%m%d-%H%M%S)-$$"
mkdir -- "$build"
cp -- "$SCRIPT_DIR/boda.lua" "$build/boda.lua"
cp -- "$SCRIPT_DIR/lock.env" "$build/lock.env"
printf '%s\n' "$expected" >"$build/source.md5"

# The whole Kenya extract is routed; config/routing.php bounds the requests sent here.
ln -- "$source_pbf" "$build/routing.osm.pbf" 2>/dev/null || cp -- "$source_pbf" "$build/routing.osm.pbf"
osmium tags-filter --omit-referenced "$build/routing.osm.pbf" 'w/highway=motorway,motorway_link' -o "$build/motorways.osm.pbf"
osmium cat "$build/motorways.osm.pbf" -f opl >"$build/motorways.opl"
osmium cat "$build/motorways.osm.pbf" -f osm >"$build/motorways.osm"
printf 'Motorway and motorway_link ways (owner review required):\n'
cat "$build/motorways.opl"

# Osmium tag expressions are case-sensitive, so filter names before comparing them in Python.
osmium tags-filter --omit-referenced "$build/routing.osm.pbf" w/name w/official_name w/alt_name -o "$build/named-ways.osm"
python3 - "$build/named-ways.osm" "$build/expressway.osm" "$build/motorways.osm" "$build/expressway-ramps.osm" <<'PY'
from collections import defaultdict, deque
import sys, xml.etree.ElementTree as ET
named_ids, seeds = set(), set()
with open(sys.argv[2], "w", encoding="utf-8") as output:
    output.write('<osm version="0.6" generator="komiut-routing">\n')
    for _, way in ET.iterparse(sys.argv[1], events=("end",)):
        if way.tag != "way":
            continue
        tags = {tag.attrib["k"]: tag.attrib["v"] for tag in way.findall("tag")}
        if any("expressway" in tags.get(key, "").casefold() for key in ("name", "official_name", "alt_name")):
            output.write(ET.tostring(way, encoding="unicode") + "\n")
            named_ids.add(way.attrib["id"])
            if "highway" in tags:
                seeds.update(node.attrib["ref"] for node in way.findall("nd"))
        way.clear()
    output.write('</osm>\n')

# Follow only motorway links, so an adjoining ordinary motorway cannot extend the exclusion.
links, node_links = {}, defaultdict(set)
for way in ET.parse(sys.argv[3]).getroot().findall("way"):
    if not any(tag.attrib == {"k": "highway", "v": "motorway_link"} for tag in way.findall("tag")):
        continue
    way_id = way.attrib["id"]
    links[way_id] = way
    for node in way.findall("nd"):
        node_links[node.attrib["ref"]].add(way_id)
pending, visited_nodes, connected = deque(seeds), set(seeds), set()
while pending:
    for way_id in node_links[pending.popleft()]:
        if way_id in connected:
            continue
        connected.add(way_id)
        for node in links[way_id].findall("nd"):
            ref = node.attrib["ref"]
            if ref not in visited_nodes:
                visited_nodes.add(ref)
                pending.append(ref)
ramps = ET.Element("osm", version="0.6", generator="komiut-routing")
for way_id in sorted(connected - named_ids, key=int):
    ramps.append(links[way_id])
ET.ElementTree(ramps).write(sys.argv[4], encoding="utf-8")
PY
osmium cat "$build/expressway.osm" -f opl >"$build/expressway.opl"
printf 'Expressway way tags:\n'
cat "$build/expressway.opl"
osmium cat "$build/expressway-ramps.osm" -f opl >"$build/expressway-ramps.opl"
printf 'Connected Expressway motorway_link ramp tags:\n'
cat "$build/expressway-ramps.opl"
python3 - "$build/expressway.osm" "$build/expressway-ramps.osm" "$build/boda.lua" <<'PY'
import pathlib, re, sys, xml.etree.ElementTree as ET
profile = re.sub(r"--[^\n]*", "", pathlib.Path(sys.argv[3]).read_text())
block = re.search(r"local\s+expressway_way_ids\s*=\s*\{([^}]*)\}", profile, re.S)
if block is None:
    raise SystemExit("boda.lua is missing its expressway_way_ids table")
blocked = set(re.findall(r"\[\s*(\d+)\s*\]\s*=\s*true", block.group(1)))
highways = []
missing = []
named = ET.parse(sys.argv[1]).getroot().findall("way")
ramps = ET.parse(sys.argv[2]).getroot().findall("way")
for way in named + ramps:
    tags = {tag.attrib["k"]: tag.attrib["v"] for tag in way.findall("tag")}
    if "highway" not in tags:
        continue
    way_id = way.attrib["id"]
    highways.append(way_id)
    forbidden = tags.get("motorcycle") == "no" and all(tags.get("motorcycle:" + direction, "no") == "no" for direction in ("forward", "backward"))
    if not forbidden and way_id not in blocked:
        missing.append(way_id)
if not highways:
    raise SystemExit("No named Expressway highways found; inspect the extract before building")
if missing:
    raise SystemExit("Expressway ways need verified exclusions in boda.lua: " + ", ".join(missing))
print(f"Expressway access guard passed for {len(highways)} ways, including {len(ramps)} connected ramps")
PY

osmium tags-filter "$build/routing.osm.pbf" n/amenity n/shop n/tourism 'n/place=suburb,neighbourhood' \
    'w/building=commercial,retail' w/landuse=retail -o "$build/poi.osm.pbf"
osmium export "$build/poi.osm.pbf" -f geojsonseq --attributes=type,id --add-unique-id=type_id -o "$build/poi.geojsonseq"

docker pull "$OSRM_IMAGE"
docker run --rm --mount "type=bind,source=$build,target=/data" --mount "type=bind,source=$build/boda.lua,target=/opt/boda.lua,readonly" \
    "$OSRM_IMAGE" osrm-extract --threads "$threads" -p /opt/boda.lua /data/routing.osm.pbf
docker run --rm --mount "type=bind,source=$build,target=/data" \
    "$OSRM_IMAGE" osrm-contract --threads "$threads" /data/routing.osrm

# OSRM creates .fileIndex as mode 0700 regardless of umask; the runtime UID needs read access.
python3 - "$build" <<'PY'
import pathlib, sys
build = pathlib.Path(sys.argv[1])
build.chmod(0o755)
for path in build.iterdir():
    if path.is_symlink():
        raise SystemExit("Unexpected symlink in the new routing build: " + path.name)
    if path.is_file():
        path.chmod(0o644)
PY

candidate="komiut-routing-candidate-$$"
docker run --detach --name "$candidate" --publish 127.0.0.1:5001:5000 \
    --user 65534:65534 --read-only --cap-drop ALL --security-opt no-new-privileges:true --memory 1536m --init \
    --mount "type=bind,source=$build,target=/data,readonly" "$OSRM_IMAGE" \
    osrm-routed --algorithm ch --max-table-size 100 --max-matching-size 100 --port 5000 /data/routing.osrm >/dev/null
ready=0
for _attempt in {1..60}; do
    if curl --silent --fail --noproxy '*' --connect-timeout 1 --max-time 2 'http://127.0.0.1:5001/nearest/v1/driving/36.825,-1.2864?number=1' >/dev/null; then
        ready=1
        break
    fi
    sleep 1
done
if (( ! ready )); then
    docker logs "$candidate" >&2 || true
    printf 'Candidate routing service did not become ready.\n' >&2
    exit 1
fi
bash "$SCRIPT_DIR/smoke.sh" http://127.0.0.1:5001
docker rm -f "$candidate" >/dev/null
candidate=''

switched=1
switch_current "$build"
"${compose[@]}" up -d --force-recreate osrm
ready=0
for _attempt in {1..30}; do
    if curl --silent --fail --noproxy '*' --connect-timeout 1 --max-time 2 \
        'http://127.0.0.1:5000/route/v1/driving/36.825,-1.2864;36.8108,-1.2676?overview=false' \
        | python3 -c 'import json,sys; sys.exit(0 if json.load(sys.stdin).get("code") == "Ok" else 1)' 2>/dev/null; then
        ready=1
        break
    fi
    sleep 1
done
(( ready )) || { printf 'Activated service failed its health check.\n' >&2; exit 1; }
complete=1

# Resolve and check each directory again immediately before deleting old builds.
python3 - "$OSRM_ROOT" "$build" "$previous" <<'PY'
import pathlib, re, shutil, sys
root = pathlib.Path(sys.argv[1]).resolve(strict=True)
keep = {pathlib.Path(path).resolve(strict=True) for path in sys.argv[2:] if path}
builds = sorted((p for p in root.iterdir() if re.fullmatch(r"build-\d{8}-\d{6}-\d+", p.name) and p.is_dir() and not p.is_symlink()), reverse=True)
for path in builds:
    resolved = path.resolve(strict=True)
    if resolved.parent != root or path.is_symlink():
        raise SystemExit("Refusing cleanup outside the routing root")
    if resolved in keep:
        continue
    if len(keep) < 2:
        keep.add(resolved)
        continue
    shutil.rmtree(resolved)
PY
printf 'Routing build active: %s\nPOI export: %s/poi.geojsonseq\n' "$build" "$build"
