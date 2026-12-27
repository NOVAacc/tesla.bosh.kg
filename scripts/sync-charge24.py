#!/usr/bin/env python3
"""Run on the map host from cron once per minute as g143326.
Configure SSH alias bosh-snapshot with a verified host key and a dedicated
read-only account/key restricted to: cat /home/g143326/charge24/soc.json
Use Python 3.8+. Stop any competing local writer before enabling cron.
"""
import datetime as dt
import fcntl
import json
import os
from pathlib import Path
import subprocess
import tempfile

DEST = Path('/home/g143326/charge24/soc.json')
LIMIT = 16 * 1024 * 1024


def validate(raw):
    if len(raw) > LIMIT:
        raise ValueError('snapshot too large')
    data = json.loads(raw.decode('utf-8'))
    rows = data['stations']
    if (data['schema_version'] != 2 or not isinstance(rows, list) or not rows
            or len(rows) != data['stations_in_response']
            or not all(isinstance(row, dict) and row.get('id') is not None
                       for row in rows)):
        raise ValueError('invalid snapshot')
    timestamp = dt.datetime.fromisoformat(data['received_at'].replace('Z', '+00:00'))
    if timestamp.tzinfo is None:
        raise ValueError('missing timezone')
    return timestamp


def update(dest, raw):
    stamp = validate(raw)
    age = (dt.datetime.now(dt.timezone.utc) - stamp).total_seconds()
    if not -60 <= age <= 900:
        raise ValueError('stale or future snapshot')
    if dest.exists() and stamp <= validate(dest.read_bytes()):
        return False
    with tempfile.NamedTemporaryFile(dir=dest.parent, delete=False) as tmp:
        try:
            tmp.write(raw)
            tmp.flush()
            os.fsync(tmp.fileno())
            tmp.close()
            os.replace(tmp.name, dest)
        finally:
            Path(tmp.name).unlink(missing_ok=True)
    return True


def main():
    with DEST.with_suffix('.sync.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        with tempfile.TemporaryFile(dir=DEST.parent) as stream:
            subprocess.run(['ssh', '-nT', '-oBatchMode=yes', '-oStrictHostKeyChecking=yes',
                            '-oConnectTimeout=8', 'bosh-snapshot', 'cat', str(DEST)],
                           stdout=stream, timeout=40, check=True)
            stream.seek(0)
            if update(DEST, stream.read(LIMIT + 1)):
                print('soc.json updated')


if __name__ == '__main__':
    main()
