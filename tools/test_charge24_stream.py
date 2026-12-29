import asyncio
import json
import unittest
from contextlib import asynccontextmanager
from pathlib import Path
from tempfile import TemporaryDirectory
from charge24_stream import Stream, RateLimited


class Collector:
    @staticmethod
    def soc_report(rows):
        return dict(stations=rows, schema_version=2, stations_in_response=len(rows))

    @staticmethod
    def save_snapshot(path, value):
        path.write_text(value)


row = dict(id="A", connectors=[])
begin = dict(kind="begin", revision=5, count=1)
page = dict(kind="page", revision=5, stations=[row])
commit = dict(kind="commit", revision=5)


class Tests(unittest.TestCase):
    def setUp(self):
        tmp = TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.path = Path(tmp.name) / "soc.json"
        Collector.save_snapshot(self.path, json.dumps(Collector.soc_report([row])))
        self.stream = Stream(self.path, Collector)

    def test_partial(self):
        old = self.path.read_bytes()
        self.stream.accept(dict(begin, count=2))
        self.stream.accept(page)
        with self.assertRaises(ValueError):
            self.stream.accept(commit)
        self.assertEqual(old, self.path.read_bytes())

    def test_resume(self):
        for event in (begin, page, commit):
            self.stream.accept(event)
        stream = Stream(self.path, Collector)
        change = dict(kind="replace", revision=6, station=dict(row, status="active"))
        stream.accept(change)
        old = self.path.read_bytes()
        stream.accept(change)
        with self.assertRaises(ValueError):
            stream.accept(dict(change, revision=8))
        self.assertEqual(old, self.path.read_bytes())
        self.assertEqual(Stream(self.path, Collector).rows["A"]["status"], "active")

    def test_pacing_disconnect_and_limit(self):
        calls = []
        waits = []

        async def sleep(seconds):
            waits.append(seconds)

        @asynccontextmanager
        async def open_feed(cursor):
            calls.append(cursor)
            if len(calls) == 3:
                raise RateLimited()

            async def events():
                yield begin
                yield page
                if len(calls) == 1:
                    raise ConnectionError()
                yield commit

            yield events()

        with self.assertRaises(RateLimited):
            asyncio.run(self.stream.run(open_feed, 4, sleep))
        self.assertEqual(calls, [None, None, 5])
        self.assertEqual(waits, [4, 4, 1, 4, 4, 1])
