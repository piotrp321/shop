"""MCP server `ash-metrics`: read-only metrics of ASH epics for Claude Code (docs/features/ash-mcp/spec.md).

Three tools over the telemetry session files (metrics.py), all marked read-only and closed-world: list_epics,
epic_metrics (with the valuation in USD when PROMETHEUS_URL is set) and compare_ash_versions. stdio transport; run
by tools/ash-mcp/run.sh in its container, registered in .mcp.json.
"""
import os
from typing import Any

from mcp.server import MCPServer
from mcp.types import ToolAnnotations

import metrics

READ_ONLY = ToolAnnotations(read_only_hint=True, destructive_hint=False, idempotent_hint=True, open_world_hint=False)

server = MCPServer(
    'ash-metrics',
    instructions='Metrics of ASH (Agentic Software House) epics of the Shop repository, from Claude Code telemetry '
                 'session files: sessions, active and lead time, tokens per model and source, compactions and the '
                 'valuation in USD (API price list, not a bill). Read-only.',
)


def _sessions():
    return metrics.load_sessions(project=os.environ.get('ASH_PROJECT', metrics.PROJECT))


@server.tool(annotations=READ_ONLY)
def list_epics(ash_version: str | None = None, since: str | None = None, limit: int = 30) -> dict[str, Any]:
    """List ASH epics, newest first: sessions, first and last time, lead time and active hours, compactions, tokens
    per kind, the subagent share of output tokens and the ASH versions used. Filters: ash_version (e.g. "ash-v2.5"),
    since (YYYY-MM-DD: epics with a session that ended on or after it); limit 1..200."""
    sessions, stats = _sessions()
    result = metrics.list_epics(sessions, ash_version=ash_version, since=since, limit=limit)
    result['source'] = stats
    return result


@server.tool(annotations=READ_ONLY)
def epic_metrics(epic: str) -> dict[str, Any]:
    """Metrics of one epic (its name as in list_epics, e.g. "staff-rbac"): totals, tokens per model split into the
    main session and subagents, every session with its branch and parent, and the valuation in USD from the local
    Prometheus when it is reachable (cost_usd None with cost_note otherwise)."""
    sessions, _ = _sessions()
    url = os.environ.get('PROMETHEUS_URL')
    cost = metrics.prometheus_cost(url) if url else (lambda *_: (None, 'Stos telemetrii nie działa; bez wyceny.'))
    return metrics.epic_metrics(sessions, epic, cost=cost)


@server.tool(annotations=READ_ONLY)
def compare_ash_versions() -> dict[str, Any]:
    """Compare ASH versions: per version the number of epics that started under it and the medians per epic of
    active hours, lead time, output tokens and compactions, plus the subagent share of output tokens."""
    sessions, _ = _sessions()
    return metrics.compare_ash_versions(sessions)


if __name__ == '__main__':
    server.run()
