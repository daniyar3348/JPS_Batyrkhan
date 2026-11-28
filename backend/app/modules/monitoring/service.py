"""Problems the administrators should hear about without watching logs (§18 of the architecture).

Every hour: background jobs that gave up, DOI deposits Crossref refused, and a disk that is filling up.
Each problem is reported once, in the hour after it happened. Payment discrepancies go to the finance
managers from the payments module instead.
"""

from __future__ import annotations

import shutil
from dataclasses import dataclass
from datetime import datetime, timedelta

from sqlalchemy import func, select
from sqlalchemy.ext.asyncio import AsyncSession

from app.core.config import Settings
from app.core.db import utcnow
from app.core.jobs import Job, slot_start
from app.modules.journals.models import Journal
from app.modules.journals.permissions import Role
from app.modules.journals.service import JournalService
from app.modules.notifications.service import queue_email
from app.modules.publishing.models import DepositStatus, DoiDeposit

WINDOW = timedelta(hours=1)
DISK_FREE_WARNING = 0.10  # warn below 10% free space


@dataclass(frozen=True)
class Report:
    lines: list[str]

    def __bool__(self) -> bool:
        return bool(self.lines)


class MonitoringService:
    def __init__(self, db: AsyncSession, settings: Settings) -> None:
        self.db = db
        self.settings = settings

    async def report(self, start: datetime, end: datetime, *, disk_path: str = "/") -> Report:
        lines: list[str] = []
        failed = (
            await self.db.execute(
                select(Job.task, func.count(), func.max(Job.last_error))
                .where(Job.status == "failed", Job.finished_at >= start, Job.finished_at < end)
                .group_by(Job.task)
                .order_by(Job.task)
            )
        ).all()
        for task, count, error in failed:
            lines.append(
                f"- Background task {task} gave up {count} time(s). Last error: {(error or '')[:300]}"
            )
        deposits = (
            await self.db.scalars(
                select(DoiDeposit).where(
                    DoiDeposit.status == DepositStatus.FAILED,
                    DoiDeposit.completed_at >= start,
                    DoiDeposit.completed_at < end,
                )
            )
        ).all()
        for deposit in deposits:
            lines.append(f"- DOI {deposit.doi} was not registered: {deposit.message[:300]}")
        usage = shutil.disk_usage(disk_path)
        free = usage.free / usage.total
        if free < DISK_FREE_WARNING:
            lines.append(
                f"- The server's disk is {100 - free * 100:.0f}% full ({usage.free // 2**30} GB free). "
                "Old Docker images can be removed with: docker image prune -a"
            )
        return Report(lines)

    async def send_alerts(self, *, now: datetime | None = None, disk_path: str = "/") -> int:
        """Report the problems of the last full hour to the administrators. Returns the e-mails queued."""
        end = slot_start(now or utcnow(), WINDOW)
        report = await self.report(end - WINDOW, end, disk_path=disk_path)
        if not report:
            return 0
        journal = await self.db.scalar(select(Journal).where(Journal.slug == self.settings.journal_slug))
        if journal is None:
            return 0
        admins = await JournalService(self.db, self.settings).users_with_role(journal.id, Role.ADMIN)
        text = (
            f"Problems on {journal.name} between {(end - WINDOW):%Y-%m-%d %H:%M} and {end:%H:%M} UTC:\n\n"
            + "\n".join(report.lines)
            + "\n\nDetails are in the server's logs (./ops.sh logs worker)."
        )
        for admin in admins:
            await queue_email(
                self.db, to=admin.email, subject=f"[{journal.name}] Problems need attention", text=text
            )
        return len(admins)
