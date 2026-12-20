"""Basic checks for pyEPG. Run from the project folder with:  python -m unittest discover tests"""

import os
import subprocess
import sys
import unittest
from unittest import mock

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, ROOT)

import funcGlobal  # noqa: E402
import requests  # noqa: E402
from providers import BauerRadio, UK_Freely  # noqa: E402


class TestGetDataType(unittest.TestCase):
    def test_whole_numbers_are_numeric(self):
        for value in (64865, "64865", " 64865 "):
            self.assertEqual(funcGlobal.getDataType(value), "Numeric", value)

    def test_text_is_string(self):
        self.assertEqual(funcGlobal.getDataType("CB6 3LW"), "String")

    def test_bools_and_decimals_are_unknown(self):
        for value in (True, False, 64865.0, None):
            self.assertEqual(funcGlobal.getDataType(value), "Unknown", value)

    def test_non_plain_digits_are_not_numeric(self):
        for value in ("\u00b2", "\u0663"):  # superscript two, Arabic-Indic three
            self.assertEqual(funcGlobal.getDataType(value), "String", value)


class TestGetUNIXTimestamp(unittest.TestCase):
    CASES = [
        ("2024-04-30", None, 1714431600),     # midnight, summer time (BST)
        ("2024-01-15", None, 1705276800),     # midnight, winter time (GMT)
        ("2024-04-30", "12:00", 1714474800),  # midday, summer time
    ]

    def test_zoneinfo(self):
        for date, time, expected in self.CASES:
            self.assertEqual(funcGlobal.getUNIXTimestamp("Europe/London", date, time), expected)

    def test_pytz(self):
        try:
            import pytz
        except ImportError:
            self.skipTest("pytz not installed")
        with mock.patch.object(funcGlobal, "getTimezoneModule", return_value=pytz):
            for date, time, expected in self.CASES:
                self.assertEqual(funcGlobal.getUNIXTimestamp("Europe/London", date, time), expected)


class TestFreely(unittest.TestCase):
    def test_url_builders_with_network_id(self):
        self.assertEqual(UK_Freely.getChannelListURL(64865), "https://www.freely.co.uk/api/channel-list?nid=64865")
        self.assertEqual(UK_Freely.getChannelListURL(" 64865 "), "https://www.freely.co.uk/api/channel-list?nid=64865")
        self.assertEqual(UK_Freely.getNowNextURL(), "https://www.freely.co.uk/api/tv-guide?nid=64865&now_next=true")
        self.assertTrue(UK_Freely.getScheduleURL(64865).startswith("https://www.freely.co.uk/api/tv-guide?nid=64865&start="))

    def test_bad_ids_give_no_url(self):
        self.assertIsNone(UK_Freely.getChannelListURL(True))
        self.assertIsNone(UK_Freely.getChannelListURL(64865.0))

    def test_find_network_id_in_replies(self):
        for reply, expected in [
            (64865, 64865), ("64865", 64865),
            ({"nid": 64865}, 64865), ({"networkId": "64865"}, 64865), ({"network_id": 64865}, 64865),
            ({"data": {"nid": 64865}}, 64865), ([{"nid": 64865}], 64865),
            ({"error": "not found"}, None), ({}, None), ("", None), ({"nid": True}, None),
        ]:
            self.assertEqual(UK_Freely.findNetworkID(reply), expected, reply)

    def _reply(self, json_data=None, text="", status=200):
        reply = mock.Mock(status_code=status, text=text)
        reply.raise_for_status.side_effect = None if status < 400 else requests.HTTPError(str(status))
        if json_data is None:
            reply.json.side_effect = ValueError("not JSON")
        else:
            reply.json.return_value = json_data
        return reply

    def test_postcode_lookup(self):
        with mock.patch.object(UK_Freely.requests, "get", return_value=self._reply({"nid": 12345})) as get:
            self.assertEqual(UK_Freely.getNetworkID("CB6 3LW"), 12345)
            self.assertEqual(get.call_args.kwargs["params"], {"postcode": "CB6 3LW"})
            self.assertEqual(UK_Freely.getChannelListURL("CB6 3LW"), "https://www.freely.co.uk/api/channel-list?nid=12345")
        with mock.patch.object(UK_Freely.requests, "get", return_value=self._reply(text="12345")):
            self.assertEqual(UK_Freely.getNetworkID("CB6 3LW"), 12345)

    def test_postcode_lookup_failures_give_none(self):
        with mock.patch.object(UK_Freely.requests, "get", side_effect=requests.ConnectionError("offline")):
            self.assertIsNone(UK_Freely.getNetworkID("CB6 3LW"))
        with mock.patch.object(UK_Freely.requests, "get", return_value=self._reply(status=404)):
            self.assertIsNone(UK_Freely.getNetworkID("CB6 3LW"))
        with mock.patch.object(UK_Freely.requests, "get", return_value=self._reply({"unexpected": "shape"})):
            self.assertIsNone(UK_Freely.getNowNextURL("CB6 3LW"))

    def test_bad_postcodes_give_none_without_lookup(self):
        with mock.patch.object(UK_Freely.requests, "get") as get:
            for postcode in ("", "   ", 64865):
                self.assertIsNone(UK_Freely.getNetworkID(postcode), postcode)
            self.assertIsNone(UK_Freely.getChannelListURL("   "))
            get.assert_not_called()
        self.assertIsNone(UK_Freely.findNetworkID({"nid": "\u00b2"}))

    def test_no_postcode_uses_default(self):
        self.assertEqual(UK_Freely.getNetworkID(), UK_Freely.defaultNetworkID)


class TestBauer(unittest.TestCase):
    def test_premium_flag(self):
        self.assertTrue(BauerRadio.getInfoShowsURL("ki1").endswith("premium=0&premium_user=0"))
        self.assertTrue(BauerRadio.getInfoShowsURL("ki1", True).endswith("premium=1&premium_user=1"))

    def test_podcast_url(self):
        self.assertEqual(BauerRadio.getPodcastMetaURL(), BauerRadio.strMetaBaseURL + "/podcastchannelsregion/GB")


class TestMain(unittest.TestCase):
    def test_runs_from_another_folder(self):
        result = subprocess.run(
            [sys.executable, os.path.join(ROOT, "main.py"), "--provider", "BauerRadio", "--providerchannelid", "ki1"],
            cwd=os.path.dirname(ROOT), capture_output=True, text=True, timeout=60,
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("shows?BrandCode=ki1", result.stdout)


if __name__ == "__main__":
    unittest.main()
