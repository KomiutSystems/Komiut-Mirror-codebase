#!/usr/bin/env python3

import csv
import json
import math
from pathlib import Path
import subprocess
import sys
import tempfile
from urllib.parse import urlencode, urlsplit


class CheckFailed(Exception):
    pass


def number(value, label, positive=False):
    if type(value) not in (int, float) or not math.isfinite(value):
        raise CheckFailed(f"{label} is not a finite number")
    if value < 0 or (positive and value == 0):
        raise CheckFailed(f"{label} is not {'positive' if positive else 'nonnegative'}")
    return value


def haversine_km(start, end):
    lat1, lng1 = map(math.radians, start)
    lat2, lng2 = map(math.radians, end)
    a = math.sin((lat2 - lat1) / 2) ** 2 + math.cos(lat1) * math.cos(lat2) * math.sin((lng2 - lng1) / 2) ** 2
    return 2 * 6371.0088 * math.asin(min(1, math.sqrt(a)))


def load_pairs(path):
    with Path(path).open(encoding="utf-8", newline="") as handle:
        reader = csv.DictReader(line for line in handle if line.strip() and not line.lstrip().startswith("#"))
        if reader.fieldnames != ["name", "from_lat", "from_lng", "to_lat", "to_lng", "expected_km"]:
            raise CheckFailed("CSV must have name,from_lat,from_lng,to_lat,to_lng,expected_km columns")
        pairs = []
        for row in reader:
            if None in row or any(value is None for value in row.values()):
                raise CheckFailed("CSV row has the wrong number of columns")
            name = row["name"].strip()
            if not name or len(name) > 100 or any(ord(char) < 32 for char in name):
                raise CheckFailed("CSV name is empty or contains control characters")
            start = (float(row["from_lat"]), float(row["from_lng"]))
            end = (float(row["to_lat"]), float(row["to_lng"]))
            for lat, lng in (start, end):
                if not math.isfinite(lat) or not math.isfinite(lng) or not -90 <= lat <= 90 or not -180 <= lng <= 180:
                    raise CheckFailed("CSV coordinates are outside geographic bounds")
            if haversine_km(start, end) <= 0:
                raise CheckFailed("CSV contains identical endpoints")
            expected = None if not row["expected_km"].strip() else number(float(row["expected_km"]), "expected_km", positive=True)
            pairs.append((name, start, end, expected))
    if len(pairs) < 10:
        raise CheckFailed("CSV must contain at least ten route pairs")
    return pairs


def validate_url(base):
    parsed = urlsplit(base)
    if parsed.scheme not in ("http", "https") or not parsed.hostname or parsed.username or parsed.password or parsed.query or parsed.fragment or parsed.path not in ("", "/"):
        raise CheckFailed("base URL must be an HTTP(S) origin without credentials")
    try:
        parsed.port
    except ValueError as error:
        raise CheckFailed("invalid base URL port") from error
    return base.rstrip("/")


def reject_constant(value):
    raise CheckFailed(f"JSON contains {value}")


def request(base, service, coordinates, query):
    points = ";".join(f"{lng:.6f},{lat:.6f}" for lat, lng in coordinates)
    url = f"{base}/{service}/v1/driving/{points}?{urlencode(query)}"
    with tempfile.TemporaryDirectory(prefix="osrm-smoke-") as directory:
        output = Path(directory) / "response.json"
        try:
            completed = subprocess.run([
                "curl", "--silent", "--show-error", "--fail", "--connect-timeout", "2",
                "--max-time", "10", "--max-filesize", "2097152", "--proto", "=http,https", "--noproxy", "*",
                "--output", str(output), "--write-out", "%{http_code} %{time_total}", url,
            ], capture_output=True, text=True, timeout=12, check=False)
        except (OSError, subprocess.TimeoutExpired) as error:
            raise CheckFailed("curl could not complete the request") from error
        if completed.returncode:
            raise CheckFailed(f"curl failed (exit {completed.returncode})")
        timing = completed.stdout.strip().split()
        if len(timing) != 2 or timing[0] != "200":
            raise CheckFailed("OSRM did not return HTTP 200")
        elapsed = number(float(timing[1]), "HTTP duration")
        if output.stat().st_size > 2097152:
            raise CheckFailed("response exceeds 2 MiB")
        body = json.loads(output.read_text(encoding="utf-8"), parse_constant=reject_constant)
    if not isinstance(body, dict) or body.get("code") != "Ok":
        raise CheckFailed("OSRM code is not Ok")
    return body, elapsed


def routes(body):
    found = body.get("routes")
    if not isinstance(found, list) or not found or not all(isinstance(r, dict) for r in found):
        raise CheckFailed("missing route")
    for result in found:
        number(result.get("distance"), "route distance", positive=True)
        number(result.get("duration"), "route duration")
    return found


# The app's own query (OsrmRouter::route): it prices the shortest alternative.
APP_ROUTE = {"overview": "full", "geometries": "polyline", "steps": "false", "alternatives": "true", "generate_hints": "false"}
APP_TIMEOUT_S = 0.5


def check_pair(base, pair):
    _, start, end, expected = pair
    body, elapsed = request(base, "route", [start, end], APP_ROUTE)
    found = routes(body)
    km = min(r["distance"] for r in found) / 1000
    fastest = found[0]["distance"] / 1000
    if elapsed >= APP_TIMEOUT_S / 2:
        raise CheckFailed(f"route took {elapsed * 1000:.0f} ms, over half the app's {APP_TIMEOUT_S * 1000:.0f} ms timeout")
    ratio = km / haversine_km(start, end)
    if not 1 <= ratio <= 2:
        raise CheckFailed(f"distance ratio {ratio:.3f} is outside [1, 2]")
    if expected is not None and not expected * 0.85 <= km <= expected * 1.15:
        raise CheckFailed(f"{km:.3f} km is outside expected {expected:.3f} km +/-15%")
    baseline = "unset" if expected is None else f"{expected:.3f} km"
    return f"distance={km:.3f} km (fastest {fastest:.3f}, {len(found)} roads) ratio={ratio:.3f} expected={baseline} {elapsed * 1000:.0f} ms"


def check_expressway(base):
    body, _ = request(base, "route", [(-1.2676, 36.8108), (-1.3192, 36.9278)], {"overview": "false", "steps": "true", "alternatives": "true"})
    legs = [leg for r in routes(body) for leg in (r.get("legs") or [None])]
    if not legs or None in legs:
        raise CheckFailed("missing route legs")
    count = 0
    for leg in legs:
        steps = leg.get("steps") if isinstance(leg, dict) else None
        if not isinstance(steps, list) or not steps:
            raise CheckFailed("missing route steps")
        for step in steps:
            name = step.get("name") if isinstance(step, dict) else None
            if not isinstance(name, str):
                raise CheckFailed("missing step name")
            if "expressway" in name.casefold():
                raise CheckFailed("route includes an Expressway step")
            count += 1
    return f"{count} steps exclude Expressway"


def check_table(base, pairs):
    candidates = list(dict.fromkeys(point for _, start, end, _ in pairs for point in (start, end)))
    if len(candidates) < 15:
        raise CheckFailed("CSV needs at least 15 distinct source points for the table")
    coordinates = candidates[:15] + [pairs[0][1]]
    body, elapsed = request(base, "table", coordinates, {
        "sources": ";".join(map(str, range(15))), "destinations": "15", "annotations": "distance,duration",
    })
    for key, count in (("sources", 15), ("destinations", 1)):
        if not isinstance(body.get(key), list) or len(body[key]) != count:
            raise CheckFailed(f"{key} has the wrong size")
    for key in ("distances", "durations"):
        rows = body.get(key)
        if not isinstance(rows, list) or len(rows) != 15:
            raise CheckFailed(f"{key} must have 15 rows")
        for row in rows:
            if not isinstance(row, list) or len(row) != 1:
                raise CheckFailed(f"{key} must have one destination per row")
            number(row[0], f"table {key}")
    if elapsed >= 0.05:
        raise CheckFailed(f"HTTP time {elapsed * 1000:.3f} ms is not below 50 ms")
    return f"15 non-null distance/duration cells in {elapsed * 1000:.3f} ms"


def main(argv=None):
    args = sys.argv[1:] if argv is None else argv
    if len(args) > 2:
        print("FAIL input: usage: smoke.sh [HTTP_BASE_URL] [OD_PAIRS_CSV]", flush=True)
        return 1
    try:
        base = validate_url(args[0] if args else "http://127.0.0.1:5001")
        pairs = load_pairs(args[1] if len(args) > 1 else Path(__file__).with_name("od-pairs.csv"))
    except (CheckFailed, OSError, ValueError) as error:
        print(f"FAIL input: {error}", flush=True)
        return 1

    checks = [(pair[0], lambda pair=pair: check_pair(base, pair)) for pair in pairs]
    checks += [("Westlands -> JKIA Expressway exclusion", lambda: check_expressway(base)), ("15x1 table", lambda: check_table(base, pairs))]
    failed = False
    for name, check in checks:
        try:
            detail = check()
            print(f"PASS {name}: {detail}", flush=True)
        except (CheckFailed, OSError, ValueError, KeyError, TypeError) as error:
            print(f"FAIL {name}: {error}", flush=True)
            failed = True
    return int(failed)


if __name__ == "__main__":
    sys.exit(main())
