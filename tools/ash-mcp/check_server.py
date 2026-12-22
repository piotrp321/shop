"""Tests of the MCP layer of server.py with the official SDK, in its container (`make ash-mcp-test`): the tools, their
read-only annotations and calls in memory, and one session over real stdio (the process `python server.py`), which
also proves that nothing but the protocol reaches stdout. Not named test_*.py: script-tests.sh runs on the host
without the SDK."""
import os
import sys
import tempfile
import unittest

from mcp.client import Client
from mcp.client.stdio import StdioServerParameters

from test_metrics import write_session

FIXTURE = tempfile.mkdtemp()
write_session(FIXTURE, 'a1', epic='alpha')
write_session(FIXTURE, 'b1', epic='beta', first='2026-12-20T08:00:00Z', last='2026-12-20T09:00:00Z')
os.environ['SHOP_METRICS_SESSIONS'] = FIXTURE
os.environ.pop('PROMETHEUS_URL', None)

import server  # noqa: E402  (reads the environment at call time; imported after it is set for clarity)


class InMemoryTest(unittest.IsolatedAsyncioTestCase):
    async def test_three_read_only_tools(self):
        async with Client(server.server) as client:
            tools = {tool.name: tool for tool in (await client.list_tools()).tools}

        self.assertEqual(sorted(tools), ['compare_ash_versions', 'epic_metrics', 'list_epics'])
        for tool in tools.values():
            self.assertTrue(tool.annotations.read_only_hint, tool.name)
            self.assertFalse(tool.annotations.destructive_hint, tool.name)
            self.assertFalse(tool.annotations.open_world_hint, tool.name)

    async def test_calls_return_structured_metrics(self):
        async with Client(server.server) as client:
            listed = await client.call_tool('list_epics', {'limit': 5})
            detail = await client.call_tool('epic_metrics', {'epic': 'alpha'})
            missing = await client.call_tool('epic_metrics', {'epic': 'gamma'})

        self.assertEqual([row['epic'] for row in listed.structured_content['epics']], ['beta', 'alpha'])
        self.assertEqual(listed.structured_content['source']['files'], 2)
        self.assertEqual(detail.structured_content['sessions'], 1)
        self.assertIsNone(detail.structured_content['cost_usd'])
        self.assertTrue(missing.is_error)


class StdioTest(unittest.IsolatedAsyncioTestCase):
    async def test_a_session_over_stdio(self):
        params = StdioServerParameters(command=sys.executable, args=['-E', '-s', os.path.join(os.path.dirname(
            os.path.abspath(__file__)), 'server.py')], env={'SHOP_METRICS_SESSIONS': FIXTURE})
        async with Client(params) as client:
            result = await client.call_tool('compare_ash_versions', {})

        self.assertEqual(result.structured_content['versions'][0]['epics'], 2)


if __name__ == '__main__':
    unittest.main()
