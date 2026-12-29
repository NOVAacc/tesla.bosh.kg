import json
import tempfile
import unittest
from email.utils import formatdate
from pathlib import Path
from unittest.mock import Mock, patch
import charge24_guard as guard


class GuardTest(unittest.TestCase):
    def test_delay(self):
        self.assertEqual(guard.delay('120', 100, 0), 120)
        self.assertEqual(guard.delay(formatdate(700, usegmt=True), 100, 0), 600)
        self.assertEqual(guard.delay('bad', 100, 10), 3600)

    def test_graphql(self):
        response = Mock(status_code=200, headers={})
        response.json.return_value = {'errors':[{'extensions':{'code':429}}]}
        with self.assertRaises(guard.Limited):
            guard.observe(response)

    def test_requests(self):
        import requests
        with tempfile.TemporaryDirectory() as tmp, patch.object(guard, 'ROOT', Path(tmp)):
            root = Path(tmp)
            (root/'collector.py').write_text("import requests\nrequests.post('https://example.invalid')\n")
            response = Mock(status_code=429, headers={'Retry-After':'1000'})
            with patch.object(requests.adapters.HTTPAdapter,'send',return_value=response) as send:
                self.assertEqual(guard.run(root,guard.execute),1)
                send.assert_called_once()
            s = json.loads((root/'collector-status.json').read_text())
            self.assertEqual(s['until']-s['attempt'],1000)

    def test_cycle(self):
        with tempfile.TemporaryDirectory() as tmp, patch('charge24_guard.time.time',return_value=1000) as clock:
            root = Path(tmp)
            def status():
                return json.loads((root/'collector-status.json').read_text())

            def success():
                guard.run(root, Mock(side_effect=AssertionError()))
                (root/'soc.json').write_text('{"received_at":"2026-12-29T10:00:00Z"}')

            self.assertEqual(guard.run(root, success),0)
            bad = Mock(side_effect=SystemExit('Ошибка сбора: Charge24 PullPoint GraphQL 429'))
            guard.run(root,bad)
            guard.run(root,bad)
            bad.assert_called_once()
            self.assertEqual(status()['until'],1300)
            self.assertEqual(status()['success'],1000)
            clock.return_value = 1300
            guard.run(root,bad)
            self.assertEqual(status()['until'],1900)
            clock.return_value = 1900
            (root/'soc.json').unlink()
            guard.run(root,success)
            self.assertEqual(status()['failures'],0)
            self.assertEqual(status()['success'],1900)

    def test_urllib_limits(self):
        from io import BytesIO
        from urllib.error import HTTPError
        for source in ('http', 'graphql'):
            with self.subTest(source=source), tempfile.TemporaryDirectory() as tmp:
                root = Path(tmp)
                (root/'collector.py').write_text("""
import json
from urllib.request import build_opener
for i in range(3):
    with build_opener().open('https://example.invalid') as response:
        json.load(response)
""")
                old = root/'soc.json'
                old.write_text('{"received_at":"previous"}')
                first = BytesIO(b'{}')
                first.status, first.headers = 200, {}
                headers = {'Retry-After':'900'}
                second = BytesIO(b'{"errors":[{"extensions":{"code":"429"}}]}')
                second.status, second.headers = 200, headers
                if source == 'http':
                    second = HTTPError('https://example.invalid',429,'limited',headers,second)
                with patch.object(guard,'ROOT',root), patch.object(
                        guard.OpenerDirector,'open',side_effect=[first,second]) as send, patch(
                        'charge24_guard.time.sleep') as sleep, patch(
                        'charge24_guard.time.monotonic',return_value=10):
                    self.assertEqual(guard.run(root,guard.execute),1)
                    self.assertEqual(guard.run(root,guard.execute),0)
                    sleep.assert_called_once_with(2)
                    self.assertEqual(send.call_count,2)
                state = json.loads((root/'collector-status.json').read_text())
                self.assertEqual(state['last_limit']['source'],source)
                self.assertEqual(state['last_limit']['request_number'],2)
                self.assertEqual(state['until']-state['attempt'],900)
                self.assertEqual(json.loads(old.read_text())['received_at'],'previous')

    def test_diagnostics(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            response = Mock(status_code=200, headers={
                'Set-Cookie':'private', 'X-RateLimit-Remaining':'0',
                'Date':'Tue, 29 Dec 2026 15:00:24 GMT'})
            response.json.return_value = {'errors':[{
                'message':'Too many requests. Retry after 60 seconds. Bearer private',
                'extensions':{'code':429, 'retryAfter':60, 'debug':'private'}}]}
            guard.run(root, lambda: guard.observe(response))
            raw = (root/'collector-status.json').read_text()
            self.assertNotIn('private',raw)
            d = json.loads(raw)['last_limit']
            self.assertIsNone(d['retry_after'])
            self.assertEqual(d['http_status'],200)
            self.assertEqual(d['rate_limits'],{'x-ratelimit-remaining':'0'})
            self.assertEqual(d['graphql']['extensions'],{'code':429,'retryAfter':60})
            self.assertIn('Too many requests.',d['graphql']['message'])
            self.assertEqual(d['pause_seconds'],300)

    def test_http_details(self):
        from io import BytesIO
        from urllib.error import HTTPError
        error = HTTPError('https://example.invalid',429,'limited',
                          {'Content-Type':'application/json','Retry-After':'30'},
                          BytesIO(b'{"errors":[{"message":"Too many requests"}]}'))
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            guard.run(root, Mock(side_effect=guard.http_limit(error)))
            d = json.loads((root/'collector-status.json').read_text())['last_limit']
            self.assertEqual(d['http_status'],429)
            self.assertEqual(d['graphql']['message'],'Too many requests')
            self.assertEqual(d['retry_after'],'30')
            self.assertEqual(d['retry_after_seconds'],30)
            self.assertEqual(d['pause_seconds'],300)
            error.close()
