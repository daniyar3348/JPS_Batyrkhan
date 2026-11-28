"""Stage 7: problems reach the administrators by e-mail; error reports carry no personal data."""

from __future__ import annotations

from datetime import UTC, datetime, timedelta

from fastapi import FastAPI

from app.core.config import Settings
from app.core.email import EmailMessage
from app.core.error_reporting import scrub
from app.core.jobs import Job
from app.modules.journals.permissions import Role
from app.modules.monitoring.service import MonitoringService
from tests.conftest import UserFactory

NOW = datetime(2026, 12, 1, 10, 20, tzinfo=UTC)


async def test_failures_are_reported_once_to_administrators(
    app: FastAPI, settings: Settings, make_user: UserFactory, run_jobs, outbox: list[EmailMessage], tmp_path
):
    await make_user("admin@example.org", [Role.ADMIN])
    await make_user("chief@example.org", [Role.EDITOR_IN_CHIEF])
    async with app.state.session_factory() as db:
        db.add_all(
            [
                # In the last full hour (09:00-10:00): reported.
                Job(
                    task="publishing.deposit_doi",
                    status="failed",
                    attempts=8,
                    max_attempts=8,
                    last_error="Crossref is unavailable (HTTP 503).",
                    finished_at=NOW - timedelta(minutes=50),
                ),
                Job(
                    task="publishing.deposit_doi",
                    status="failed",
                    attempts=8,
                    max_attempts=8,
                    last_error="timeout",
                    finished_at=NOW - timedelta(minutes=40),
                ),
                # Earlier: already reported an hour ago.
                Job(
                    task="notifications.send_email",
                    status="failed",
                    attempts=5,
                    max_attempts=5,
                    last_error="SMTP down",
                    finished_at=NOW - timedelta(hours=2),
                ),
            ]
        )
        await db.commit()
        sent = await MonitoringService(db, settings).send_alerts(now=NOW, disk_path=str(tmp_path))
        await db.commit()
    assert sent == 1
    await run_jobs()
    [message] = [m for m in outbox if m.to == "admin@example.org"]
    assert "publishing.deposit_doi gave up 2 time(s)" in message.text
    assert "SMTP down" not in message.text
    assert not [m for m in outbox if m.to == "chief@example.org"]

    # A quiet hour sends nothing.
    async with app.state.session_factory() as db:
        assert (
            await MonitoringService(db, settings).send_alerts(
                now=NOW + timedelta(hours=1), disk_path=str(tmp_path)
            )
            == 0
        )


def test_error_reports_carry_no_personal_data():
    event = {
        "request": {
            "method": "POST",
            "url": "https://editorial.example.kz/api/v1/auth/login?email=asel@example.org",
            "data": {"email": "asel@example.org", "password": "secret"},
            "headers": {"Cookie": "jps_session=abc"},
            "cookies": {"jps_session": "abc"},
        },
        "user": {"email": "asel@example.org", "ip_address": "10.0.0.1"},
        "breadcrumbs": {"values": [{"category": "query", "data": {"params": ["asel@example.org"]}}]},
        "exception": {"values": [{"type": "ValueError"}]},
    }
    cleaned = scrub(event, {})
    assert cleaned["request"] == {"method": "POST", "url": "https://editorial.example.kz/api/v1/auth/login"}
    assert "user" not in cleaned
    assert "asel@example.org" not in str(cleaned)
    assert cleaned["exception"] == {"values": [{"type": "ValueError"}]}
