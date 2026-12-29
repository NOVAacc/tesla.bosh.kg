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


def retry_seconds(value, now):
    raw = str(value or '').strip()
    try:
        seconds = int(raw) if re.fullmatch('[0-9]{1,10}', raw) else math.ceil(
            parsedate_to_datetime(raw).timestamp() - now)
        if 0 <= seconds <= 9999999999:
            return seconds
    except (TypeError, ValueError, OverflowError, OSError):
        pass
    return None


def delay(value, now, failures):
    seconds = retry_seconds(value, now)
    if seconds:
        return seconds
    return min(3600, 300 * 2 ** min(failures, 4))


def safe_time(value):
    if value is None:
        return None
    raw = str(value).strip()
    if re.fullmatch(r'[0-9]{1,10}', raw):
        return raw
    if re.fullmatch(r'(Mon|Tue|Wed|Thu|Fri|Sat|Sun), \d\d [A-Za-z]{3} \d{4} \d\d:\d\d:\d\d GMT', raw):
        return raw
    return '[invalid]'


def safe_message(value):
    # Keep rate-limit language only. Never persist arbitrary server text.
    if not isinstance(value, str) or not value:
        return None
    words = set(('too many requests request rate limit exceeded limited throttled '
                 'please try again later retry after in seconds second minutes minute '
                 'per hour wait s sec ms error graphql pullpoint 429 for this client '
                 'you have reached the maximum number of allowed your ip address '
                 'слишком много запросов превышен лимит повторите попытку через '
                 'секунд минут позже').split())
    def filter_word(match):
        word = match.group()
        if word.lower() in words or re.fullmatch('[0-9]{1,5}', word):
            return word
        return '[hidden]'

    text = re.sub(r'[\w]+|[^\w\s.,:!()\-]', filter_word, value[:320])
    return ' '.join(re.sub(r'(?:\[hidden\][.,:\- ]*)+', '[hidden] ', text).split())


class Limited(BaseException):
    def __init__(self, headers, source, err=None):
        h = {k.lower(): v for k, v in (headers or {}).items()}
        super().__init__(h.get('retry-after'), source)
        self.details = dict(http_status=200 if source == 'graphql' else 429,
                            response_at=int(time.time()),
                            server_date=safe_time(h.get('date')),
                            retry_after=safe_time(h.get('retry-after')))
        self.details['rate_limits'] = {
            k: v for k, v in h.items()
            if re.fullmatch(r'(x-)?ratelimit-(limit|remaining|reset)', k)
            and re.fullmatch('[0-9]{1,13}', str(v))}
        for key in ('ratelimit', 'ratelimit-policy'):
            value = h.get(key, '')
            if value and re.fullmatch(r'[0-9 =,;wrtq.]{1,120}', value):
                self.details['rate_limits'][key] = value
        if err:
            ext = err.get('extensions')
            fields = dict(err)
            if isinstance(ext, dict):
                fields.update(ext)
            allowed = ('code', 'status', 'statusCode', 'retryAfter', 'retryAfterSeconds',
                       'limit', 'remaining', 'reset')
            self.details['graphql'] = dict(
                message=safe_message(err.get('message')),
                extensions={k: fields[k] for k in allowed if k in fields and
                            isinstance(fields[k], (int, str)) and re.fullmatch(
                                r'[0-9]{1,13}|RATE_LIMITED|RATE_LIMIT_EXCEEDED|TOO_MANY_REQUESTS|THROTTLED',
                                str(fields[k]))})


def http_limit(response):
    headers = response.headers or {}
    err = None
    if 'json' in headers.get('Content-Type', '').lower():
        try:
            raw = getattr(response, 'raw', None)
            data = raw.read(32768, decode_content=True) if raw is not None else response.read(32768)
            body = json.loads(data)
            errors = body.get('errors') if isinstance(body, dict) else None
            if isinstance(errors, list):
                err = next((e for e in errors if isinstance(e, dict)), None)
        except Exception:
            # A missing or truncated error body must never suppress the pause.
            pass
    return Limited(headers, 'http', err)


def observe(response):
    if response.status_code == 429:
        raise http_limit(response)
    if response.status_code == 200:
        try:
            body = response.json()
        except ValueError:
            return
        check_body(body, response.headers)
        return body


def check_body(body, headers):
    errors = body.get('errors') if isinstance(body, dict) else None
    for err in errors if isinstance(errors, list) else []:
        if not isinstance(err, dict):
            continue
        ext = err.get('extensions') or {}
        codes = [err.get('code'), err.get('status')]
        if isinstance(ext, dict):
            codes.extend(ext.get(k) for k in ('code','status','statusCode'))
        if any(str(v) in ('429', 'RATE_LIMITED', 'RATE_LIMIT_EXCEEDED', 'TOO_MANY_REQUESTS') for v in codes) or re.search(
                r'\b429\b|too many requests', str(err.get('message','')), re.I):
            raise Limited(headers, 'graphql', err)


def interval(root):
    try:
        value = int((root / 'collector-interval.txt').read_text().strip())
        if value in (1, 3, 5, 10, 15, 30, 60):
            return value * 60
    except (OSError, ValueError):
        pass
    return 300


def execute(events=None):
    if events is None:
        events = []
    # Store only start time and outcome. 0 = failed/unconfirmed, 1 = OK.
    def begin(request):
        url = getattr(request, 'full_url', None) or getattr(request, 'url', request)
        if str(url).split('?')[0].rstrip('/') == 'https://charge24.app/graphql':
            events.append([int(time.time()), 0])
            return events[-1]

    def finish(event, body):
        if event and isinstance(body, dict) and body.get('data') is not None and not body.get('errors'):
            event[1] = 1
        return body

    current = None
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
        nonlocal current
        pace()
        current = begin(args[1] if len(args) > 1 else kwargs.get('fullurl'))
        try:
            return opener(*args, **kwargs)
        except HTTPError as exc:
            if exc.code != 429:
                raise
            limit = http_limit(exc)
            exc.close()
            raise limit from None

    def loaded(fp, *args, **kwargs):
        body = load(fp, *args, **kwargs)
        if getattr(fp, 'status', None) == 200:
            check_body(body, fp.headers)
            finish(current, body)
        return body

    def checked(*args, **kwargs):
        nonlocal current
        pace()
        current = begin(args[1] if len(args) > 1 else kwargs.get('request'))
        response = original(*args, **kwargs)
        try:
            if response.status_code == 429 or (
                    not kwargs.get('stream') and 'json' in response.headers.get('Content-Type','').lower()):
                finish(current, observe(response))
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
            if current:
                current[1] = 429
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
        started = int(time.time())
        if (state.get('until', 0) > time.time() or
                started < state.get('started_at', 0) + interval(root)):
            return 0
        before = snapshot.stat().st_mtime_ns if snapshot.exists() else None
        error = None
        retry = None
        source = number = None
        details = {}
        events = []
        stations = None
        tick = time.monotonic()
        try:
            try:
                if collect is execute:
                    collect(events)
                else:
                    collect()
            except SystemExit as exc:
                if exc.code not in (None, 0):
                    raise
            report = json.loads(snapshot.read_text()) if snapshot.exists() else {}
            if not report.get('received_at') or snapshot.stat().st_mtime_ns == before:
                error = 'snapshot'
            elif isinstance(report.get('stations'), list):
                stations = len(report['stations'])
            elif type(report.get('stations_in_response')) is int:
                stations = report['stations_in_response']
        except Limited as exc:
            error, retry = '429', exc.args[0]
            source = exc.args[1] if len(exc.args) > 1 else 'unknown'
            details = exc.details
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
        if error == '429' and events and not events[-1][1] and source is None:
            events[-1][1] = 429
        state.setdefault('tracking_since', started)
        history = [e for e in state.get('events', []) if e[0] > now - 86400]
        state.update(started_at=started, events=history + events,
                     last_run=dict(requests=len(events), successful=sum(e[1] == 1 for e in events),
                                   limited=sum(e[1] == 429 for e in events),
                                   seconds=round(time.monotonic() - tick, 2), stations=stations))
        n = state.get('failures', 0)
        state.update(attempt=now, error=error, until=0, failures=0)
        if error == '429':
            seconds = max(delay(None, now, n), delay(retry, now, n))
            state.update(until=now + seconds, failures=n + 1,
                         last_limit=dict(at=now, source=source or 'collector',
                                         request_number=number, pause_seconds=seconds,
                                         backoff_seconds=delay(None, now, n),
                                         retry_after_seconds=retry_seconds(retry, now), **details))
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
