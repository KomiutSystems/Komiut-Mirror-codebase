#!/usr/bin/env python3

import argparse
import json
from pathlib import Path
import unittest
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import urlopen
import xml.etree.ElementTree as ET


FIXTURE = Path(__file__).with_name("profile.osm")
BASE_URL = "http://127.0.0.1:15001"


def fixture_roads():
    document = ET.parse(FIXTURE).getroot()
    nodes = {
        node.attrib["id"]: (float(node.attrib["lon"]), float(node.attrib["lat"]))
        for node in document.findall("node")
    }
    roads = {}
    for way in document.findall("way"):
        tags = {tag.attrib["k"]: tag.attrib["v"] for tag in way.findall("tag")}
        points = [nodes[ref.attrib["ref"]] for ref in way.findall("nd")]
        start, end = points[0], points[-1]
        roads[tags["name"]] = (
            tuple(a * 0.9 + b * 0.1 for a, b in zip(start, end)),
            tuple(a * 0.1 + b * 0.9 for a, b in zip(start, end)),
        )
    return roads


ROADS = fixture_roads()


class ProfileTest(unittest.TestCase):
    def route(self, name, reverse=False):
        points = ROADS[name][::-1] if reverse else ROADS[name]
        coordinates = ";".join(f"{lon:.7f},{lat:.7f}" for lon, lat in points)
        query = urlencode({"overview": "false", "steps": "true", "radiuses": "1;1"})
        url = f"{BASE_URL}/route/v1/driving/{coordinates}?{query}"
        try:
            with urlopen(url, timeout=5) as response:
                return json.load(response)
        except HTTPError as error:
            return json.load(error)

    def successful_route(self, name, reverse=False):
        body = self.route(name, reverse)
        self.assertEqual("Ok", body.get("code"), (name, body))
        self.assertEqual(1, len(body["routes"]))
        route = body["routes"][0]
        self.assertGreater(route["distance"], 150)
        self.assertLess(route["distance"], 200)
        self.assertGreater(route["duration"], 0)
        names = {
            step["name"]
            for leg in route["legs"]
            for step in leg["steps"]
            if step.get("name")
        }
        self.assertEqual({name}, names, "The route snapped onto another fixture road")
        return route

    def assert_speed(self, name, speed, reverse=False):
        route = self.successful_route(name, reverse)
        self.assertAlmostEqual(speed, 3.6 * route["distance"] / route["duration"], delta=0.2)
        return route

    def assert_restricted(self, route):
        classes = {
            value
            for leg in route["legs"]
            for step in leg["steps"]
            for intersection in step["intersections"]
            for value in intersection.get("classes", [])
        }
        self.assertIn("restricted", classes)

    def test_requested_class_speeds(self):
        speeds = {
            "motorway_link": 20,
            "trunk": 30,
            "trunk_link": 30,
            "primary": 28,
            "primary_link": 28,
            "secondary": 26,
            "secondary_link": 25,
            "tertiary": 24,
            "tertiary_link": 20,
            "unclassified": 22,
            "residential": 20,
            "living_street": 10,
            "service": 15,
            "track": 12,
            "winter_road": 20,
            "ice_road": 15,
        }
        for highway, speed in speeds.items():
            with self.subTest(highway=highway):
                self.assert_speed(highway, speed)

    def test_high_maxspeed_cannot_raise_boda_speed(self):
        self.assert_speed("residential_high_limit", 20)

    def test_low_maxspeed_still_reduces_speed(self):
        self.assert_speed("residential_low_limit", 8)

    def test_directional_limits_remain_directional(self):
        self.assert_speed("directional_limits", 20)
        self.assert_speed("directional_limits", 8, reverse=True)

    def test_surface_penalty_is_preserved(self):
        self.assert_speed("mud_track", 10)

    def test_estate_access_is_routable_and_snappable(self):
        for access in ("private", "delivery", "customers", "destination"):
            with self.subTest(access=access):
                route = self.successful_route("estate_" + access)
                self.assert_restricted(route)

    def test_destination_track_is_allowed_and_restricted(self):
        self.assert_restricted(self.assert_speed("destination_track", 12))

    def test_motorcycle_permissions_override_broader_bans(self):
        for name in ("motorcycle_over_access", "motorcycle_over_motor_vehicle"):
            with self.subTest(name=name):
                self.assert_speed(name, 20)

    def test_motorcycle_and_general_no_remain_blocked(self):
        for name in ("motorcycle_no", "access_no", "Nairobi Expressway"):
            with self.subTest(name=name):
                self.assertEqual("NoSegment", self.route(name).get("code"))

    def test_verified_expressway_id_blocks_untagged_way(self):
        for name in ("expressway_blocked_id", "expressway_ramp_id"):
            with self.subTest(name=name):
                self.assertEqual("NoSegment", self.route(name).get("code"))

    def test_regular_oneway_is_preserved(self):
        self.assert_speed("oneway", 20)
        self.assertEqual("NoRoute", self.route("oneway", reverse=True).get("code"))

    def test_motorcycle_oneway_exception_is_respected(self):
        self.assert_speed("motorcycle_oneway_exception", 20)
        self.assert_speed("motorcycle_oneway_exception", 20, reverse=True)

    def test_motorways_are_not_blanket_banned(self):
        self.assert_speed("ordinary_motorway", 30)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description="Check a local OSRM built from profile.osm and infra/routing/boda.lua")
    parser.add_argument("--url", default=BASE_URL)
    args = parser.parse_args()
    parsed = urlsplit(args.url)
    if parsed.scheme != "http" or parsed.hostname not in ("127.0.0.1", "localhost", "host.docker.internal"):
        parser.error("Use the local synthetic-fixture OSRM service")
    BASE_URL = args.url.rstrip("/")
    unittest.main(argv=[__file__], verbosity=2)
