#!/usr/bin/env python3

import contextlib
import csv
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import importlib.util
import json
import math
from pathlib import Path
import subprocess
import sys
import tempfile
import threading
import time
import unittest
from urllib.parse import parse_qs, urlsplit

sys.dont_write_bytecode = True
ROOT = Path(__file__).resolve().parents[3]
SCRIPT = ROOT / "infra/routing/smoke-check.py"
PAIRS = SCRIPT.with_name("od-pairs.csv")
SPEC = importlib.util.spec_from_file_location("routing_smoke", SCRIPT)
smoke = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(smoke)


@contextlib.contextmanager
def fixture_server(scenario="ok"):
    class Handler(BaseHTTPRequestHandler):
        def do_GET(self):
            parsed = urlsplit(self.path)
            query = parse_qs(parsed.query)
            points = [tuple(map(float, item.split(",")))[::-1] for item in parsed.path.rsplit("/", 1)[1].split(";")]
            if scenario == "http_error":
                self.send_response(503)
                self.end_headers()
                return
            if scenario == "malformed":
                self.send_response(200)
                self.end_headers()
                self.wfile.write(b"not JSON")
                return
            if "/table/" in parsed.path:
                if len(points) != 16 or query != {"sources": [";".join(map(str, range(15)))], "destinations": ["15"], "annotations": ["distance,duration"]}:
                    self.send_error(400)
                    return
                if scenario == "slow_table":
                    time.sleep(0.08)
                body = {"code": "Ok", "sources": [{}] * 15, "destinations": [{}], "distances": [[1200]] * 15, "durations": [[120]] * 15}
                if scenario == "null_table":
                    body["distances"][3] = [None]
                if scenario == "invalid_duration":
                    body["durations"][3] = [True]
                if scenario == "wrong_table_shape":
                    body["durations"] = [[120]] * 14
            else:
                distance = smoke.haversine_km(points[0], points[1]) * 1000 * 1.2
                if scenario == "short_route":
                    distance *= 0.5
                if scenario == "long_route":
                    distance *= 2
                if scenario == "nan_route":
                    distance = math.nan
                body = {"code": "Ok", "routes": [{"distance": distance, "duration": 200, "legs": [{"steps": [{"name": "Waiyaki Way"}]}, {"steps": [{"name": "Mombasa Road"}]}]}]}
                if scenario == "no_route":
                    body = {"code": "NoRoute"}
                if scenario == "expressway" and query.get("steps") == ["true"]:
                    body["routes"][0]["legs"][1]["steps"][0]["name"] = "Nairobi ExPrEsSwAy"
                if scenario == "missing_steps" and query.get("steps") == ["true"]:
                    body["routes"][0]["legs"][1]["steps"] = []
            encoded = json.dumps(body).encode()
            self.send_response(200)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(encoded)))
            self.end_headers()
            self.wfile.write(encoded)

        def log_message(self, *args):
            pass

    server = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
    thread = threading.Thread(target=server.serve_forever, daemon=True)
    thread.start()
    try:
        yield f"http://127.0.0.1:{server.server_port}"
    finally:
        server.shutdown()
        server.server_close()
        thread.join(timeout=2)


class SmokeTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory(prefix="routing-smoke-fixtures-")
        self.addCleanup(temporary.cleanup)
        self.pairs = Path(temporary.name) / "pairs.csv"
        with self.pairs.open("w", newline="") as handle:
            writer = csv.writer(handle)
            writer.writerow(["name", "from_lat", "from_lng", "to_lat", "to_lng", "expected_km"])
            for name, start, end, _ in smoke.load_pairs(PAIRS):
                writer.writerow([name, *start, *end, ""])

    def run_smoke(self, scenario="ok", pairs=None):
        with fixture_server(scenario) as base:
            return subprocess.run([sys.executable, "-B", str(SCRIPT), base, str(pairs or self.pairs)], capture_output=True, text=True, timeout=30, check=False)

    def test_all_twelve_checks_pass_when_optional_baselines_are_empty(self):
        self.assertTrue(all(pair[3] is None for pair in smoke.load_pairs(self.pairs)))
        result = self.run_smoke()
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertEqual(12, len(result.stdout.splitlines()))
        self.assertEqual(12, result.stdout.count("PASS "))

    def test_expected_distance_is_checked_when_a_measured_baseline_is_present(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "pairs.csv"
            with self.pairs.open(newline="") as handle:
                rows = list(csv.DictReader(handle))
            for row in rows:
                start = (float(row["from_lat"]), float(row["from_lng"]))
                end = (float(row["to_lat"]), float(row["to_lng"]))
                row["expected_km"] = str(smoke.haversine_km(start, end) * 1.2)
            with path.open("w", newline="") as handle:
                writer = csv.DictWriter(handle, fieldnames=list(rows[0]))
                writer.writeheader()
                writer.writerows(rows)
            result = self.run_smoke(pairs=path)
            self.assertEqual(0, result.returncode, result.stdout + result.stderr)
            rows[0]["expected_km"] = "100"
            with path.open("w", newline="") as handle:
                writer = csv.DictWriter(handle, fieldnames=list(rows[0]))
                writer.writeheader()
                writer.writerows(rows)
            result = self.run_smoke(pairs=path)
            self.assertNotEqual(0, result.returncode)
            self.assertIn("outside expected", result.stdout)

    def test_build_and_extract_date_comments_do_not_change_the_pairs(self):
        path = self.pairs.with_name("commented-pairs.csv")
        lines = self.pairs.read_text().splitlines()
        path.write_text(
            "# build_date=2026-12-04\n# osm_extract_date=2026-12-03\n\n"
            + "\n".join([*lines[:4], "  # retained build provenance", *lines[4:]]) + "\n"
        )
        self.assertEqual(smoke.load_pairs(self.pairs), smoke.load_pairs(path))
        result = self.run_smoke(pairs=path)
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertEqual(12, result.stdout.count("PASS "))

    def test_bad_route_responses_fail(self):
        for scenario in ("no_route", "short_route", "long_route", "nan_route", "malformed", "http_error"):
            with self.subTest(scenario=scenario):
                result = self.run_smoke(scenario)
                self.assertNotEqual(0, result.returncode, result.stdout)
                self.assertEqual(12, len(result.stdout.splitlines()))
                self.assertIn("FAIL Kencom", result.stdout)

    def test_expressway_name_in_a_later_leg_fails_case_insensitively(self):
        result = self.run_smoke("expressway")
        self.assertNotEqual(0, result.returncode)
        self.assertIn("FAIL Westlands -> JKIA Expressway exclusion: route includes", result.stdout)

    def test_missing_steps_do_not_pass_expressway_check(self):
        result = self.run_smoke("missing_steps")
        self.assertNotEqual(0, result.returncode)
        self.assertIn("missing route steps", result.stdout)

    def test_invalid_and_slow_tables_fail(self):
        for scenario in ("null_table", "invalid_duration", "wrong_table_shape", "slow_table"):
            with self.subTest(scenario=scenario):
                result = self.run_smoke(scenario)
                self.assertNotEqual(0, result.returncode)
                self.assertIn("FAIL 15x1 table:", result.stdout)

    def test_bad_base_urls_are_rejected_without_network(self):
        for base in ("file:///tmp/osrm", "http://user:password@localhost", "http://localhost?token=secret", "http://localhost:bad"):
            with self.subTest(base=base):
                with self.assertRaises(smoke.CheckFailed):
                    smoke.validate_url(base)

    def test_incomplete_csv_fails_before_network(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "pairs.csv"
            path.write_text("name,from_lat,from_lng,to_lat,to_lng,expected_km\nonly,-1.28,36.82,-1.27,36.81,\n")
            with self.assertRaises(smoke.CheckFailed):
                smoke.load_pairs(path)


if __name__ == "__main__":
    unittest.main()
