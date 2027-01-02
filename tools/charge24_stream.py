"""Offline prototype for an authorized change feed. No network or cron entry.

Adapter contract (internal, not a Charge24 wire protocol):
open_feed(cursor) returns an async context manager yielding an async iterator.
After resume, replay consecutive full station replacements or start a new
snapshot. A snapshot consists of begin, paced pages, then commit at the same
revision. The adapter must request pages lazily and propagate RateLimited.
Only confirmed, contiguous state may refresh the map. Use a separate output
directory for testing. Never run two writers against the same snapshot.
"""
import asyncio
import json


class RateLimited(Exception):
    """Stop until the upstream service allows resumption."""


class Stream:
    def __init__(self, path, collector):
        self.path, self.collector = path, collector
        self.rows, self.cursor = {}, None
        self.pending = None
        if path.exists():
            doc = json.loads(path.read_text())
            rows = doc["stations"]
            if doc["schema_version"] != 2 or not rows or len(rows) != doc["stations_in_response"]:
                raise ValueError("invalid snapshot")
            self.rows = self.index(rows)
            self.cursor = doc.get("feed_revision")

    @staticmethod
    def index(rows):
        result = {}
        for row in rows:
            key = row["id"]
            if not key or key in result or row.get("deleted") or not isinstance(row.get("connectors"), list):
                raise ValueError("invalid station")
            result[key] = row
        return result

    def accept(self, event):
        kind, rev = event["kind"], event["revision"]
        if type(rev) is not int or rev < 0:
            raise ValueError("invalid revision")
        if kind == "begin":
            if self.cursor is not None and rev < self.cursor:
                raise ValueError("old snapshot")
            self.pending = (rev, event["count"], {})
            return
        if self.pending is not None:
            expected, count, staged = self.pending
            if rev != expected:
                raise ValueError("snapshot changed")
            if kind == "page":
                batch = self.index(event["stations"])
                if not batch or staged.keys() & batch.keys() or len(staged) + len(batch) > count:
                    raise ValueError("invalid page")
                staged.update(batch)
                return
            if kind != "commit" or len(staged) != count:
                raise ValueError("incomplete snapshot")
            rows = staged
        else:
            if self.cursor is None or kind not in ("replace", "delete"):
                raise ValueError("initial snapshot required")
            if rev <= self.cursor:
                return
            if rev != self.cursor + 1:
                raise ValueError("missing events")
            rows = self.rows.copy()
            if kind == "delete":
                del rows[event["id"]]
            else:
                rows.update(self.index([event["station"]]))
        if not rows:
            raise ValueError("empty snapshot")
        report = self.collector.soc_report(list(rows.values()))
        report["feed_revision"] = rev
        self.collector.save_snapshot(self.path, json.dumps(report, allow_nan=False) + "\n")
        self.rows, self.cursor, self.pending = rows, rev, None

    async def run(self, open_feed, page_interval, sleep=asyncio.sleep):
        if not 0 < page_interval < float("inf"):
            raise ValueError("positive page interval required")
        delay = 1
        while True:
            self.pending = None
            try:
                async with open_feed(self.cursor) as feed:
                    async for event in feed:
                        previous = self.cursor
                        self.accept(event)
                        if self.cursor != previous:
                            delay = 1
                        if event["kind"] in ("begin", "page"):
                            await sleep(page_interval)
            except ConnectionError:
                pass
            await sleep(delay)
            delay = min(300, delay * 2)
