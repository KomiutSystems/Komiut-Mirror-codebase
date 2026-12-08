#!/usr/bin/env bash
# Owner: launch AL2023 arm64 t4g.large for the first Kenya build (extract peaks ~5.3GB), then run on t4g.small
# (serving Kenya takes ~1GB); resize to t4g.large again to rebuild. Standard CPU credits, 20GB gp3, public IPv4.
# Owner: restrict inbound 5000 to the app security group; assign the SSM IAM role.
# Owner: create the EC2 status-check auto-recover alarm and copy the POI export to S3.
# Owner: set ROUTING_URL and ROUTING_DRIVER in SSM after review; this script does neither.
# Stage the whole infra/routing bundle together before executing this bootstrap.
set -euo pipefail
umask 022

[[ $EUID -eq 0 ]] || { printf 'Run this bootstrap as root.\n' >&2; exit 1; }
# shellcheck source=/dev/null
source /etc/os-release
[[ $ID == amzn && $VERSION_ID == 2023 && $(uname -m) == aarch64 ]] || {
    printf 'This bootstrap requires Amazon Linux 2023 arm64.\n' >&2
    exit 1
}
SCRIPT_DIR=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
for file in build.sh boda.lua compose.yml lock.env smoke.sh smoke-check.py od-pairs.csv; do
    [[ -f $SCRIPT_DIR/$file ]] || { printf 'Stage the complete routing bundle; missing %s.\n' "$file" >&2; exit 1; }
done

dnf install -y docker python3 util-linux coreutils tar gzip \
    gcc-c++ cmake make boost-devel expat-devel zlib-devel bzip2-devel lz4-devel
command -v curl >/dev/null || dnf install -y curl-minimal
systemctl enable --now docker

swap=/var/lib/komiut-routing/swapfile
install -d -m 0700 "${swap%/*}"
[[ ! -L $swap ]] || { printf 'Refusing a symlink swap file.\n' >&2; exit 1; }
# A Kenya osrm-extract peaks near 5.3GB: 4GB of swap lets a 4GB box rebuild in place.
if [[ -e $swap && $(stat -c %s "$swap") != 4294967296 ]]; then
    if swapon --noheadings --show=NAME | grep -Fxq "$swap"; then swapoff "$swap"; fi
    truncate -s 0 "$swap"
    dd if=/dev/zero of="$swap" bs=1M count=4096 status=none
    mkswap "$swap"
fi
if [[ ! -e $swap ]]; then
    dd if=/dev/zero of="$swap" bs=1M count=4096 status=none
    chmod 0600 "$swap"
    mkswap "$swap"
fi
[[ -f $swap && $(stat -c %s "$swap") == 4294967296 ]] || {
    printf 'Existing routing swap must be a regular 4GB file.\n' >&2
    exit 1
}
if ! swapon --noheadings --show=NAME | grep -Fxq "$swap"; then
    swapon "$swap"
fi
if ! grep -Eq '^/var/lib/komiut-routing/swapfile[[:space:]]' /etc/fstab; then
    printf '%s none swap sw 0 0\n' "$swap" >>/etc/fstab
fi

work=$(mktemp -d /var/tmp/komiut-routing-bootstrap.XXXXXXXX)
cleanup() {
    local resolved
    resolved=$(realpath -e -- "$work")
    if [[ ! -L $work && ${resolved%/*} == /var/tmp && ${resolved##*/} == komiut-routing-bootstrap.* ]]; then
        rm -rf -- "$resolved"
    fi
}
trap cleanup EXIT

fetch() {
    local url=$1 destination=$2 checksum=$3
    curl --fail --location --retry 3 --proto '=https' --proto-redir '=https' \
        --connect-timeout 15 --max-time 600 "$url" -o "$destination"
    printf '%s  %s\n' "$checksum" "$destination" | sha256sum --check --status
}

# Compose 2.39.4 supports the Docker Engine shipped with AL2023.
fetch https://github.com/docker/compose/releases/download/v2.39.4/docker-compose-linux-aarch64 \
    "$work/docker-compose" 49082844b87f03cdcd5f5bbef1ba8c9c897b7a2dfb80cea18d61ec8ca6117e0c
install -D -m 0755 "$work/docker-compose" /usr/local/lib/docker/cli-plugins/docker-compose
docker compose version

# AL2023 has no osmium-tool package; build the pinned tool with one compiler process.
if ! command -v osmium >/dev/null || [[ $(osmium --version | head -n1) != 'osmium version 1.19.0' ]]; then
    fetch https://codeload.github.com/osmcode/osmium-tool/tar.gz/refs/tags/v1.19.0 \
        "$work/osmium.tar.gz" 192713eef894735cf2d0dbeed3f8def67c067198e553de01d4a1f14417a64019
    fetch https://codeload.github.com/osmcode/libosmium/tar.gz/refs/tags/v2.23.1 \
        "$work/libosmium.tar.gz" eb47d8163396c73870dbf27819dcadda0c56f0191935c4f8659d1e61b261552f
    fetch https://codeload.github.com/mapbox/protozero/tar.gz/refs/tags/v1.8.2 \
        "$work/protozero.tar.gz" 68d1df951b4d8397355c8fc9ffed40d9c06282a877fe847403feac6edcee3ef1
    mkdir -p "$work/json/nlohmann"
    fetch https://raw.githubusercontent.com/nlohmann/json/v3.12.0/single_include/nlohmann/json.hpp \
        "$work/json/nlohmann/json.hpp" aaf127c04cb31c406e5b04a63f1ae89369fccde6d8fa7cdda1ed4f32dfc5de63
    tar -xzf "$work/osmium.tar.gz" -C "$work"
    tar -xzf "$work/libosmium.tar.gz" -C "$work"
    tar -xzf "$work/protozero.tar.gz" -C "$work"
    # AL2023's Boost 1.75 ships no BoostConfig.cmake; CMake's FindBoost module finds it.
    sed -i 's/^find_package(Boost CONFIG 1\.55\.0 /find_package(Boost 1.55.0 /' "$work/osmium-tool-1.19.0/CMakeLists.txt"
    grep -q '^find_package(Boost 1\.55\.0 REQUIRED COMPONENTS program_options)' "$work/osmium-tool-1.19.0/CMakeLists.txt"
    cmake -S "$work/osmium-tool-1.19.0" -B "$work/build" \
        -DCMAKE_BUILD_TYPE=Release -DBUILD_TESTING=OFF \
        -DOSMIUM_INCLUDE_DIR="$work/libosmium-2.23.1/include" \
        -DPROTOZERO_INCLUDE_DIR="$work/protozero-1.8.2/include" \
        -DNLOHMANN_INCLUDE_DIR="$work/json"
    cmake --build "$work/build" --parallel 1
    install -m 0755 "$work/build/src/osmium" /usr/local/bin/osmium
fi
osmium --version

mkdir -p -- "${OSRM_ROOT:-/srv/osrm}"
OSRM_ROOT=$(realpath -e -- "${OSRM_ROOT:-/srv/osrm}")
[[ $OSRM_ROOT != / ]] || { printf 'OSRM_ROOT must be a dedicated directory.\n' >&2; exit 1; }
export OSRM_ROOT
if [[ $SCRIPT_DIR != "$OSRM_ROOT" ]]; then
    for file in build.sh boda.lua compose.yml lock.env smoke.sh smoke-check.py od-pairs.csv user-data.sh; do
        install -m 0644 "$SCRIPT_DIR/$file" "$OSRM_ROOT/$file"
    done
fi
chmod 0755 "$OSRM_ROOT/build.sh" "$OSRM_ROOT/smoke.sh" "$OSRM_ROOT/user-data.sh"
bash "$OSRM_ROOT/build.sh"
docker compose --project-name komiut-routing --project-directory "$OSRM_ROOT" \
    --env-file "$OSRM_ROOT/lock.env" -f "$OSRM_ROOT/compose.yml" up -d

# After boot, from an app server with ROUTING_PRIVATE_IP set:
# curl --fail "http://${ROUTING_PRIVATE_IP}:5000/nearest/v1/driving/36.825,-1.2864?number=1"
# On the routing instance: bash /srv/osrm/smoke.sh http://127.0.0.1:5000
# During the first build: free -m
