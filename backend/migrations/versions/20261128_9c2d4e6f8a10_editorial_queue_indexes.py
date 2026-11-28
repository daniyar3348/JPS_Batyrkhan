"""Indexes for the editorial queue: newest manuscripts first, and co-authors found by address.

Found by the load tests: without them the queue read every manuscript and every contributor.

Revision ID: 9c2d4e6f8a10
Revises: 7a1e2f9c3d40
Create Date: 2026-11-28
"""

from __future__ import annotations

from collections.abc import Sequence

import sqlalchemy as sa
from alembic import op

revision: str = "9c2d4e6f8a10"
down_revision: str | Sequence[str] | None = "7a1e2f9c3d40"
branch_labels: str | Sequence[str] | None = None
depends_on: str | Sequence[str] | None = None


def upgrade() -> None:
    op.create_index(
        "ix_submissions_inbox",
        "submissions",
        ["journal_id", "submitted_at", "id"],
        postgresql_where=sa.text("submitted_at IS NOT NULL"),
    )
    op.create_index("ix_contributors_email", "contributors", ["email"])


def downgrade() -> None:
    op.drop_index("ix_contributors_email", table_name="contributors")
    op.drop_index("ix_submissions_inbox", table_name="submissions")
