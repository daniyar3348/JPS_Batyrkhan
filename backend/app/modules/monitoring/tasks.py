"""The hourly check for problems (see service.py)."""

from __future__ import annotations

from datetime import timedelta
from typing import Any

from app.core.jobs import JobContext, periodic, task
from app.modules.monitoring.service import MonitoringService

SEND_ALERTS = "monitoring.send_alerts"


@task(SEND_ALERTS, max_attempts=3)
async def send_alerts(ctx: JobContext, payload: dict[str, Any]) -> None:
    async with ctx.session_factory() as db, db.begin():
        await MonitoringService(db, ctx.settings).send_alerts()


periodic(SEND_ALERTS, every=timedelta(hours=1))
