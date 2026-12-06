#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
REPO=$(cd -- "$SCRIPT_DIR/../../.." && pwd -P)
# shellcheck source=/dev/null
source "$REPO/infra/routing/lock.env"
[[ $OSRM_IMAGE =~ ^ghcr\.io/project-osrm/osrm-backend(:[a-zA-Z0-9._-]+)?@sha256:[a-f0-9]{64}$ ]] || {
    printf 'lock.env must pin the official OSRM image.\n' >&2; exit 1;
}
command -v docker >/dev/null || { printf 'Docker is required.\n' >&2; exit 1; }
native_path() {
    if command -v cygpath >/dev/null; then cygpath -am "$1"; else printf '%s\n' "$1"; fi
}
repository=$(native_path "$REPO")
export MSYS_NO_PATHCONV=1
daemon=$(docker info --format '{{.OSType}}|{{.OperatingSystem}}')
network=()
case "$daemon" in
    linux\|*Docker\ Desktop*) ;;
    linux\|*) network=(--network host --add-host host.docker.internal:127.0.0.1) ;;
    *) printf 'Docker must run Linux containers.\n' >&2; exit 1 ;;
esac

prefix="komiut-routing-fixtures-$(date -u +%Y%m%d%H%M%S)-$$-$RANDOM"
volume="$prefix-data"
volume_created=0
containers=("$prefix-extract" "$prefix-contract" "$prefix-server" "$prefix-tests")
cleanup() {
    local status=$? container
    trap - EXIT
    for container in "${containers[@]}"; do
        if docker container inspect "$container" >/dev/null 2>&1 && ! docker rm -f "$container" >/dev/null; then
            printf 'Could not remove fixture container: %s\n' "$container" >&2
            if (( status == 0 )); then status=1; fi
        fi
    done
    if (( volume_created )) && ! docker volume rm "$volume" >/dev/null; then
        printf 'Could not remove fixture volume: %s\n' "$volume" >&2
        if (( status == 0 )); then status=1; fi
    fi
    exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

test_image=komiut-routing-fixture-tests:local
docker build --tag "$test_image" - <<'DOCKERFILE'
FROM python:3.12-slim@sha256:5b5fe805d367f8f5a359ded6ab2652b7f9a206453ee6ee789c0045ba6ec15016
RUN apt-get update && apt-get install -y --no-install-recommends bash curl coreutils util-linux \
    && rm -rf /var/lib/apt/lists/*
ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1
USER 1000:1000
DOCKERFILE

docker volume create "$volume" >/dev/null
volume_created=1
docker run --rm --name "$prefix-extract" \
    --mount "type=volume,source=$volume,target=/data" \
    --mount "type=bind,source=$repository/tests/Fixtures/routing/profile.osm,target=/input.osm,readonly" \
    --mount "type=bind,source=$repository/infra/routing/boda.lua,target=/opt/boda.lua,readonly" \
    "$OSRM_IMAGE" bash -ec 'cp /input.osm /data/profile.osm; exec osrm-extract --threads 2 -p /opt/boda.lua /data/profile.osm'
docker run --rm --name "$prefix-contract" --mount "type=volume,source=$volume,target=/data" \
    "$OSRM_IMAGE" bash -ec 'osrm-contract --threads 2 /data/profile.osrm; chmod 0644 /data/*'
docker run --detach --name "$prefix-server" --publish 127.0.0.1:15001:5000 \
    --user 65534:65534 --read-only --cap-drop ALL --security-opt no-new-privileges:true --init \
    --mount "type=volume,source=$volume,target=/data,readonly" "$OSRM_IMAGE" \
    osrm-routed --algorithm ch --max-table-size 100 --max-matching-size 100 --port 5000 /data/profile.osrm >/dev/null

docker run --rm --name "$prefix-tests" "${network[@]}" --user 1000:1000 \
    --mount "type=bind,source=$repository,target=/repo,readonly" "$test_image" bash -ec '
        ready=0
        for attempt in {1..30}; do
            if curl --silent --fail --noproxy "*" --connect-timeout 1 --max-time 2 \
                "http://host.docker.internal:15001/nearest/v1/driving/36.7,-1.1?number=1" >/dev/null; then
                ready=1; break
            fi
            sleep 1
        done
        (( ready )) || { printf "Fixture OSRM did not become ready.\n" >&2; exit 1; }
        printf "Running routing fixtures as UID %s\n" "$(id -u)"
        workspace=$(mktemp -d /tmp/routing-fixtures.XXXXXXXX)
        mkdir -p "$workspace/infra" "$workspace/tests/Fixtures"
        cp -R /repo/infra/routing "$workspace/infra/"
        cp -R /repo/tests/Fixtures/routing "$workspace/tests/Fixtures/"
        python3 "$workspace/tests/Fixtures/routing/test_build.py"
        python3 "$workspace/tests/Fixtures/routing/test_smoke.py"
        python3 "$workspace/tests/Fixtures/routing/test_package_user_data.py"
        python3 "$workspace/tests/Fixtures/routing/test_profile.py" --url http://host.docker.internal:15001
    '
