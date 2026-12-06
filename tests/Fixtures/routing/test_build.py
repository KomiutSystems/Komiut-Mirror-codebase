#!/usr/bin/env python3
"""Exercise build orchestration offline; OSRM and smoke checks are tested separately."""

import hashlib
from datetime import datetime, timedelta, timezone
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest


REPO = Path(__file__).resolve().parents[3]
STUB = r'''#!/usr/bin/env python3
import hashlib, json, os, pathlib, sys, xml.etree.ElementTree as ET
tool = pathlib.Path(sys.argv[0]).name
args = sys.argv[1:]
state = pathlib.Path(os.environ["STUB_STATE"])
with (state / "events").open("a") as log:
    log.write(json.dumps([tool, *args]) + "\n")
def output_path():
    return pathlib.Path(args[args.index("-o") + 1])
if tool == "curl":
    url = next(arg for arg in args if arg.startswith("http"))
    if url.endswith(".md5"):
        digest = "0" * 32 if os.environ.get("STUB_BAD_CHECKSUM") else hashlib.md5(b"kenya-fixture").hexdigest()
        output_path().write_text(digest + "  kenya-latest.osm.pbf\n")
    elif url.endswith(".osm.pbf"):
        output_path().write_bytes(b"kenya-fixture")
    else:
        if ":5000/" in url and os.environ.get("STUB_BAD_ACTIVE"):
            sys.exit(22)
        print('{"code":"Ok"}')
elif tool == "osmium":
    if args[0] == "cat":
        root = ET.parse(args[1]).getroot()
        if args[args.index("-f") + 1] == "osm":
            print(ET.tostring(root, encoding="unicode"))
        else:
            for way in root.findall("way"):
                tags = ",".join(tag.attrib["k"] + "=" + tag.attrib["v"] for tag in way.findall("tag"))
                print("w" + way.attrib["id"] + " T" + tags)
    elif args[0] == "tags-filter" and output_path().name == "motorways.osm.pbf":
        root = ET.Element("osm", version="0.6")
        def road(way_id, highway, nodes, name=None, forbidden=False):
            way = ET.SubElement(root, "way", id=str(way_id))
            for ref in nodes:
                ET.SubElement(way, "nd", ref=str(ref))
            ET.SubElement(way, "tag", k="highway", v=highway)
            if name:
                ET.SubElement(way, "tag", k="name", v=name)
            if forbidden:
                ET.SubElement(way, "tag", k="motorcycle", v="no")
            if way_id == 400 and os.environ.get("STUB_RAMP_DIRECTIONAL"):
                ET.SubElement(way, "tag", k="motorcycle:" + os.environ["STUB_RAMP_DIRECTIONAL"], v="yes")
        road(300, "motorway", (2, 90), "Other Motorway")
        road(500, "motorway_link", (90, 91), "Unrelated Ramp")
        if os.environ.get("STUB_RAMPS"):
            forbidden = bool(os.environ.get("STUB_RAMPS_TAGGED"))
            road(400, "motorway_link", (2, 3), forbidden=forbidden)
            road(401, "motorway_link", (3, 4), "Airport Ramp", forbidden)
            road(402, "motorway_link", (4, 2), forbidden=forbidden)
        ET.ElementTree(root).write(output_path(), encoding="unicode")
    elif args[0] == "tags-filter" and output_path().name == "named-ways.osm":
        root = ET.Element("osm", version="0.6")
        if not os.environ.get("STUB_NO_EXPRESSWAY"):
            way = ET.SubElement(root, "way", id="100")
            ET.SubElement(way, "nd", ref="1")
            ET.SubElement(way, "nd", ref="2")
            ET.SubElement(way, "tag", k=os.environ.get("STUB_EXPRESSWAY_KEY", "name"), v=os.environ.get("STUB_EXPRESSWAY_NAME", "Nairobi Expressway"))
            ET.SubElement(way, "tag", k="highway", v="motorway")
            if not os.environ.get("STUB_UNTAGGED"):
                ET.SubElement(way, "tag", k="motorcycle", v="no")
            if os.environ.get("STUB_NAME_DIRECTIONAL"):
                ET.SubElement(way, "tag", k="motorcycle:" + os.environ["STUB_NAME_DIRECTIONAL"], v="yes")
        if os.environ.get("STUB_EXTRA_UNTAGGED"):
            other = ET.SubElement(root, "way", id="101")
            ET.SubElement(other, "tag", k="official_name", v="NORTH EXPRESSWAY")
            ET.SubElement(other, "tag", k="highway", v="motorway_link")
        ordinary = ET.SubElement(root, "way", id="200")
        ET.SubElement(ordinary, "tag", k="name", v="Ordinary Road")
        ET.SubElement(ordinary, "tag", k="highway", v="primary")
        ET.ElementTree(root).write(output_path(), encoding="unicode")
    else:
        output_path().write_bytes(b"fixture")
elif tool == "docker":
    if args[0] == "compose" and "up" in args:
        counter = state / "ups"
        n = int(counter.read_text()) + 1 if counter.exists() else 1
        counter.write_text(str(n))
        if n == 1 and os.environ.get("STUB_RESTART_FAIL"):
            sys.exit(7)
    elif args[0] == "run" and "osrm-extract" in args:
        mount = next(arg for arg in args if arg.startswith("type=bind,source=") and arg.endswith("target=/data"))
        directory = mount.split("source=", 1)[1].split(",target=", 1)[0]
        (pathlib.Path(directory) / "nairobi.osrm").write_bytes(b"graph")
        file_index = pathlib.Path(directory) / "nairobi.osrm.fileIndex"
        file_index.write_bytes(b"index")
        file_index.chmod(0o700)
elif tool == "sleep":
    pass
else:
    raise SystemExit("Unknown stub: " + tool)
'''


class BuildPipelineTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix="routing-build-test-")
        self.addCleanup(self.temp.cleanup)
        self.workspace = Path(self.temp.name)
        self.root = self.workspace / "osrm"
        self.root.mkdir()
        self.bundle = self.workspace / "bundle"
        self.bundle.mkdir()
        self.state = self.workspace / "state"
        self.state.mkdir()
        self.bin = self.workspace / "bin"
        self.bin.mkdir()
        shutil.copy(REPO / "infra/routing/build.sh", self.bundle / "build.sh")
        shutil.copy(REPO / "infra/routing/lock.env", self.bundle / "lock.env")
        (self.bundle / "boda.lua").write_text("local expressway_way_ids = {\n}\n")
        (self.bundle / "compose.yml").write_text("services: {}\n")
        (self.bundle / "smoke.sh").write_text(
            '#!/usr/bin/env bash\n'
            'printf \'["smoke"]\\n\' >> "$STUB_STATE/events"\n'
            '[[ "${STUB_SMOKE_FAIL:-0}" != 1 ]]\n'
        )
        (self.bin / "stub.py").write_text(STUB)
        (self.bin / "stub.py").chmod(0o755)
        for tool in ("curl", "docker", "osmium", "sleep"):
            (self.bin / tool).symlink_to("stub.py")
        self.previous = self.root / "build-20260101-000000-1"
        self.previous.mkdir()
        (self.previous / "keep").write_text("previous graph")
        (self.root / "current").symlink_to(self.previous.name)
        self.env = {
            **os.environ,
            "PATH": str(self.bin) + os.pathsep + os.environ["PATH"],
            "OSRM_ROOT": str(self.root),
            "STUB_STATE": str(self.state),
        }

    def run_build(self, *, umask=-1, **flags):
        return subprocess.run(
            ["bash", str(self.bundle / "build.sh")],
            env={**self.env, **flags},
            text=True,
            capture_output=True,
            timeout=30,
            umask=umask,
        )

    def events(self):
        path = self.state / "events"
        return [json.loads(line) for line in path.read_text().splitlines()] if path.exists() else []

    def assert_previous(self):
        self.assertEqual(self.previous, (self.root / "current").resolve())
        self.assertEqual("previous graph", (self.previous / "keep").read_text())

    def test_promotes_after_smoke_and_prunes_only_managed_builds(self):
        obsolete = self.root / "build-20251201-000000-1"
        obsolete.mkdir()
        (self.root / "manual-data").mkdir()
        outside = self.workspace / "outside"
        outside.mkdir()
        (outside / "keep").write_text("external")
        (self.root / "build-20251101-000000-1").symlink_to(outside)

        result = self.run_build()
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        current = (self.root / "current").resolve()
        self.assertNotEqual(self.previous, current)
        self.assertTrue((current / "poi.geojsonseq").exists())
        self.assertTrue((self.previous / "keep").exists())
        self.assertFalse(obsolete.exists())
        self.assertTrue((self.root / "manual-data").is_dir())
        self.assertEqual("external", (outside / "keep").read_text())
        events = self.events()
        smoke = events.index(["smoke"])
        activate = next(i for i, event in enumerate(events) if event[:2] == ["docker", "compose"] and "up" in event)
        self.assertLess(smoke, activate)
        self.assertEqual(2, len([p for p in self.root.glob("build-*") if not p.is_symlink()]))

    def test_geofabrik_downloads_upgrade_http_redirects_without_allowing_http(self):
        result = self.run_build()
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        cache = self.root / "downloads/geofabrik.hsts"
        host, expiry = cache.read_text().strip().split(" ", 1)
        self.assertEqual("download.geofabrik.de", host)
        expires = datetime.strptime(expiry, '"%Y%m%d %H:%M:%S"').replace(tzinfo=timezone.utc)
        self.assertGreater(expires, datetime.now(timezone.utc) + timedelta(hours=23))
        self.assertLessEqual(expires, datetime.now(timezone.utc) + timedelta(days=1))
        downloads = [event for event in self.events() if event[0] == "curl" and any(arg.startswith("https://download.geofabrik.de/") for arg in event)]
        self.assertEqual(2, len(downloads))
        for call in downloads:
            self.assertEqual(str(cache), call[call.index("--hsts") + 1])
            self.assertEqual("=https", call[call.index("--proto") + 1])
            self.assertEqual("=https", call[call.index("--proto-redir") + 1])

    def test_compose_reads_the_only_image_pin_and_every_invocation_loads_lock_env(self):
        routing = REPO / "infra/routing"
        image = next(line.removeprefix("OSRM_IMAGE=") for line in (routing / "lock.env").read_text().splitlines() if line.startswith("OSRM_IMAGE="))
        digest = image.split("@", 1)[1]
        self.assertRegex(digest, r"^sha256:[a-f0-9]{64}$")
        for directory in (routing, REPO / "tests/Fixtures/routing"):
            for path in directory.rglob("*"):
                if path.is_file() and path != routing / "lock.env":
                    self.assertNotIn(digest.encode(), path.read_bytes(), str(path))
        self.assertRegex((routing / "compose.yml").read_text(), r"image:\s*\$\{OSRM_IMAGE:\?[^}]+\}")
        calls = []
        for path in routing.rglob("*.sh"):
            for line in path.read_text().replace("\\\n", " ").splitlines():
                if "docker compose" in line and not line.lstrip().startswith("#") and "compose version" not in line:
                    calls.append(line)
                    self.assertIn("--env-file", line, str(path))
                    self.assertIn("lock.env", line, str(path))
        self.assertTrue(calls)
        if shutil.which("docker"):
            environment = {key: value for key, value in os.environ.items() if key not in ("OSRM_IMAGE", "OSRM_ROOT", "OSRM_BIND")}
            result = subprocess.run(
                ["docker", "compose", "--env-file", str(routing / "lock.env"), "-f", str(routing / "compose.yml"), "config", "--format", "json"],
                env=environment, capture_output=True, text=True, timeout=30,
            )
            self.assertEqual(0, result.returncode, result.stdout + result.stderr)
            self.assertEqual(image, json.loads(result.stdout)["services"]["osrm"]["image"])

    def test_restrictive_umask_still_creates_readable_graph_and_matches_runtime_hardening(self):
        result = self.run_build(umask=0o077)
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        current = (self.root / "current").resolve()
        self.assertEqual(0o755, current.stat().st_mode & 0o777)
        self.assertEqual(0o644, (current / "nairobi.osrm.fileIndex").stat().st_mode & 0o777)
        self.assertTrue(all(path.stat().st_mode & 0o004 for path in current.iterdir() if path.is_file()))
        candidate = next(event for event in self.events() if event[:2] == ["docker", "run"] and "--detach" in event)
        for option, value in (("--user", "65534:65534"), ("--cap-drop", "ALL"), ("--security-opt", "no-new-privileges:true"), ("--memory", "1536m")):
            self.assertEqual(value, candidate[candidate.index(option) + 1])
        self.assertIn("--read-only", candidate)
        self.assertIn("--init", candidate)

    def test_unreadable_existing_root_is_rejected_before_download_without_chmod(self):
        self.root.chmod(0o700)
        result = self.run_build()
        self.assertNotEqual(0, result.returncode)
        self.assert_previous()
        self.assertIn("OSRM_ROOT must be readable and traversable", result.stderr)
        self.assertEqual(0o700, self.root.stat().st_mode & 0o777)
        self.assertFalse(any(event[0] == "curl" for event in self.events()))

    def test_smoke_failure_keeps_current_and_never_activates(self):
        result = self.run_build(STUB_SMOKE_FAIL="1")
        self.assertNotEqual(0, result.returncode)
        self.assert_previous()
        self.assertFalse((self.state / "ups").exists())
        self.assertEqual([self.previous], list(self.root.glob("build-*")))

    def test_restart_failure_restores_previous_build(self):
        result = self.run_build(STUB_RESTART_FAIL="1")
        self.assertNotEqual(0, result.returncode)
        self.assert_previous()
        self.assertEqual("2", (self.state / "ups").read_text())
        self.assertIn("Previous routing build restored", result.stderr)
        self.assertEqual([self.previous], list(self.root.glob("build-*")))

    def test_checksum_failure_preserves_current(self):
        result = self.run_build(STUB_BAD_CHECKSUM="1")
        self.assertNotEqual(0, result.returncode)
        self.assert_previous()
        self.assertFalse(any(event[0] == "osmium" for event in self.events()))

    def test_nonempty_unrelated_blocklist_does_not_allow_untagged_expressway(self):
        (self.bundle / "boda.lua").write_text("local expressway_way_ids = { [999] = true }\n")
        result = self.run_build(STUB_UNTAGGED="1")
        self.assertNotEqual(0, result.returncode)
        self.assert_previous()
        self.assertIn("need verified exclusions in boda.lua: 100", result.stderr)
        self.assertFalse(any("osrm-extract" in event for event in self.events()))

    def test_verified_way_id_can_exclude_an_untagged_expressway(self):
        (self.bundle / "boda.lua").write_text("local expressway_way_ids = { [100] = true }\n")
        result = self.run_build(STUB_UNTAGGED="1")
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)

    def test_mixed_case_in_each_name_tag_is_checked(self):
        for key in ("name", "official_name", "alt_name"):
            with self.subTest(key=key):
                result = self.run_build(STUB_UNTAGGED="1", STUB_EXPRESSWAY_KEY=key, STUB_EXPRESSWAY_NAME="Nairobi eXpReSsWaY")
                self.assertNotEqual(0, result.returncode)
                self.assert_previous()
                self.assertIn("need verified exclusions in boda.lua: 100", result.stderr)

    def test_report_preserves_matching_tags_and_excludes_unrelated_named_ways(self):
        result = self.run_build(STUB_EXPRESSWAY_KEY="alt_name", STUB_EXPRESSWAY_NAME="NAIROBI EXPRESSWAY")
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        current = (self.root / "current").resolve()
        report = (current / "expressway.opl").read_text()
        self.assertIn("w100 Talt_name=NAIROBI EXPRESSWAY,highway=motorway,motorcycle=no", report)
        self.assertNotIn("w200", report)
        self.assertNotIn("Ordinary Road", result.stdout)

    def test_every_matching_highway_requires_a_verified_exclusion(self):
        (self.bundle / "boda.lua").write_text("local expressway_way_ids = { [100] = true }\n")
        result = self.run_build(STUB_UNTAGGED="1", STUB_EXTRA_UNTAGGED="1")
        self.assertNotEqual(0, result.returncode)
        self.assert_previous()
        self.assertIn("need verified exclusions in boda.lua: 101", result.stderr)

    def test_connected_untagged_ramp_chain_is_rejected_before_extraction(self):
        result = self.run_build(STUB_RAMPS="1")
        self.assertNotEqual(0, result.returncode)
        self.assert_previous()
        self.assertIn("need verified exclusions in boda.lua: 400, 401, 402", result.stderr)
        self.assertFalse(any("osrm-extract" in event for event in self.events()))

    def test_all_connected_ramps_need_coverage_but_other_motorways_do_not(self):
        (self.bundle / "boda.lua").write_text("local expressway_way_ids = { [400] = true, [401] = true }\n")
        result = self.run_build(STUB_RAMPS="1")
        self.assertNotEqual(0, result.returncode)
        self.assert_previous()
        self.assertIn("need verified exclusions in boda.lua: 402", result.stderr)
        (self.bundle / "boda.lua").write_text("local expressway_way_ids = { [400] = true, [401] = true, [402] = true }\n")
        result = self.run_build(STUB_RAMPS="1")
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        ramps = ((self.root / "current").resolve() / "expressway-ramps.opl").read_text()
        self.assertIn("w400 Thighway=motorway_link", ramps)
        self.assertIn("w401 Thighway=motorway_link,name=Airport Ramp", ramps)
        self.assertIn("w402 Thighway=motorway_link", ramps)
        self.assertNotIn("w300", ramps)
        self.assertNotIn("w500", ramps)
        self.assertIn("including 3 connected ramps", result.stdout)

    def test_motorcycle_no_is_sufficient_for_connected_ramps(self):
        result = self.run_build(STUB_RAMPS="1", STUB_RAMPS_TAGGED="1")
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertIn("including 3 connected ramps", result.stdout)

    def test_named_way_directional_permissions_require_a_verified_id(self):
        for direction in ("forward", "backward"):
            with self.subTest(direction=direction):
                result = self.run_build(STUB_NAME_DIRECTIONAL=direction)
                self.assertNotEqual(0, result.returncode)
                self.assert_previous()
                self.assertIn("need verified exclusions in boda.lua: 100", result.stderr)
        (self.bundle / "boda.lua").write_text("local expressway_way_ids = { [100] = true }\n")
        result = self.run_build(STUB_NAME_DIRECTIONAL="forward")
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)

    def test_connected_ramp_directional_permissions_require_a_verified_id(self):
        for direction in ("forward", "backward"):
            with self.subTest(direction=direction):
                result = self.run_build(STUB_RAMPS="1", STUB_RAMPS_TAGGED="1", STUB_RAMP_DIRECTIONAL=direction)
                self.assertNotEqual(0, result.returncode)
                self.assert_previous()
                self.assertIn("need verified exclusions in boda.lua: 400", result.stderr)
        (self.bundle / "boda.lua").write_text("local expressway_way_ids = { [400] = true }\n")
        result = self.run_build(STUB_RAMPS="1", STUB_RAMPS_TAGGED="1", STUB_RAMP_DIRECTIONAL="backward")
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)

    def test_missing_expressway_data_does_not_pass_the_guard(self):
        result = self.run_build(STUB_NO_EXPRESSWAY="1")
        self.assertNotEqual(0, result.returncode)
        self.assert_previous()
        self.assertIn("No named Expressway highways found", result.stderr)

    def test_unsafe_current_symlink_is_rejected_without_deleting_target(self):
        outside = self.workspace / "build-20250101-000000-1"
        outside.mkdir()
        (outside / "keep").write_text("external")
        (self.root / "current").unlink()
        (self.root / "current").symlink_to(outside)
        result = self.run_build()
        self.assertNotEqual(0, result.returncode)
        self.assertEqual("external", (outside / "keep").read_text())
        self.assertEqual(outside, (self.root / "current").resolve())

    def test_failed_first_activation_stops_service_and_removes_current(self):
        (self.root / "current").unlink()
        result = self.run_build(STUB_BAD_ACTIVE="1")
        self.assertNotEqual(0, result.returncode)
        self.assertFalse((self.root / "current").is_symlink())
        self.assertTrue(any(event[:2] == ["docker", "compose"] and "stop" in event for event in self.events()))
        self.assertEqual([self.previous], list(self.root.glob("build-*")))

    def test_concurrent_build_is_rejected_before_download(self):
        import fcntl
        with (self.root / ".build.lock").open("w") as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            result = self.run_build()
        self.assertNotEqual(0, result.returncode)
        self.assertIn("Another routing build is running", result.stderr)
        self.assertFalse(any(event[0] == "curl" for event in self.events()))


if __name__ == "__main__":
    unittest.main()
