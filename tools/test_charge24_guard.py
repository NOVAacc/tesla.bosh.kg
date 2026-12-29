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
