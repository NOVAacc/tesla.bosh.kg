"""Run beside collector.py, using the same Python interpreter and working directory."""
import fcntl
import json
import math
import os
import re
import runpy
from urllib.request import OpenerDirector
from urllib.error import HTTPError
from contextlib import ExitStack
import sys
import time
from email.utils import parsedate_to_datetime
from pathlib import Path
from unittest.mock import patch

ROOT = Path(__file__).resolve().parent


def delay(value, now, failures):
    raw = str(value or '').strip()
    try:
        seconds = int(raw) if re.fullmatch('[0-9]{1,10}', raw) else math.ceil(
            parsedate_to_datetime(raw).timestamp() - now)
        if 0 < seconds <= 9999999999:
            return seconds
    except (TypeError, ValueError, OverflowError, OSError):
        pass
    return min(3600, 300 * 2 ** min(failures, 4))


class Limited(BaseException):
    pass


def observe(response):
    if response.status_code == 429:
        raise Limited(response.headers.get('Retry-After'), 'http')
    if response.status_code == 200:
        try:
            body = response.json()
        except ValueError:
            return
        check_body(body, response.headers)


def check_body(body, headers):
    errors = body.get('errors') if isinstance(body, dict) else None
    for err in errors if isinstance(errors, list) else []:
        if not isinstance(err, dict):
            continue
        ext = err.get('extensions') or {}
        codes = [err.get('code'), err.get('status')]
        if isinstance(ext, dict):
            codes.extend(ext.get(k) for k in ('code','status','statusCode'))
        if any(str(v) == '429' for v in codes) or re.search(
                r'\b429\b|too many requests', str(err.get('message','')), re.I):
            raise Limited(headers.get('Retry-After'), 'graphql')


def execute():
    try:
        import requests
    except ImportError:
        requests = None
    if requests:
        original = requests.adapters.HTTPAdapter.send
    opener = OpenerDirector.open
    load = json.load
    last_start = None
    count = 0

    def pace():
        nonlocal last_start, count
        if last_start is not None:
            wait = 2 - (time.monotonic() - last_start)
            if wait > 0:
                time.sleep(wait)
        last_start = time.monotonic()
        count += 1

    def opened(*args, **kwargs):
        pace()
        try:
            return opener(*args, **kwargs)
        except HTTPError as exc:
            if exc.code != 429:
                raise
            exc.close()
            raise Limited((exc.headers or {}).get('Retry-After'), 'http') from None

    def loaded(fp, *args, **kwargs):
        body = load(fp, *args, **kwargs)
        if getattr(fp, 'status', None) == 200:
            check_body(body, fp.headers)
        return body

    def checked(*args, **kwargs):
        pace()
        response = original(*args, **kwargs)
        try:
            if response.status_code == 429 or (
                    not kwargs.get('stream') and 'json' in response.headers.get('Content-Type','').lower()):
                observe(response)
        except Limited:
            response.close()
            raise
        return response

    with ExitStack() as stack:
        stack.enter_context(patch.object(OpenerDirector, 'open', opened))
        stack.enter_context(patch.object(json, 'load', loaded))
        if requests:
            stack.enter_context(patch.object(requests.adapters.HTTPAdapter, 'send', checked))
        try:
            runpy.run_path(str(ROOT / 'collector.py'), run_name='__main__')
        except Limited as exc:
            exc.request_number = count
            raise


def run(root, collect):
    path = root / 'collector-status.json'
    snapshot = root / 'soc.json'
    with (root / '.charge24-guard.lock').open('a') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return 0
        state = json.loads(path.read_text()) if path.exists() else {}
        if state.get('until', 0) > time.time():
            return 0
        before = snapshot.stat().st_mtime_ns if snapshot.exists() else None
        error = None
        retry = None
        source = number = None
        try:
            try:
                collect()
            except SystemExit as exc:
                if exc.code not in (None, 0):
                    raise
            if snapshot.stat().st_mtime_ns == before or not json.loads(snapshot.read_text()).get('received_at'):
                error = 'snapshot'
        except Limited as exc:
            error, retry = '429', exc.args[0]
            source = exc.args[1] if len(exc.args) > 1 else 'unknown'
            number = getattr(exc, 'request_number', None)
        except (Exception, SystemExit) as exc:
            response = getattr(exc, 'response', None)
            if (getattr(response, 'status_code', None) == 429 or getattr(exc, 'code', None) == 429
                    or re.search(r'\b429\b', str(exc))):
                error = '429'
                retry = (getattr(response, 'headers', None) or getattr(exc, 'headers', {}) or {}).get('Retry-After')
            else:
                error = 'timeout' if 'timeout' in type(exc).__name__.lower() else 'failed'
        now = math.ceil(time.time())
        n = state.get('failures', 0)
        state.update(attempt=now, error=error, until=0, failures=0)
        if error == '429':
            seconds = max(delay(None, now, n), delay(retry, now, n))
            state.update(until=now + seconds, failures=n + 1,
                         last_limit=dict(at=now, source=source or 'collector',
                                         request_number=number, pause_seconds=seconds))
        elif not error:
            state['success'] = now
        temp = path.with_suffix('.tmp')
        temp.write_text(json.dumps(state))
        os.replace(temp, path)
        print('Charge24', error or 'OK', 'until', state['until'])
        return int(bool(error))


if __name__ == '__main__':
    os.umask(0o077)
    sys.exit(run(ROOT, execute))
