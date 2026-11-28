"""Fill a test database to a realistic size for load tests (never run it against production).

    cd backend && uv run python ../loadtest/seed.py --manuscripts 2000 --published 500

Adds manuscripts in every stage (about a year's worth for the target journal, §1.4) and copies of an
already published article into the read model, so lists, search and the public API work on real volumes.
Run after seed-demo and after at least one article has been published (the copies are made from it).
"""

from __future__ import annotations

import argparse
import asyncio
import random
import sys
from datetime import timedelta
from pathlib import Path

from sqlalchemy import func, select, text

sys.path.insert(0, str(Path(__file__).resolve().parent.parent / "backend"))

from app import models  # noqa: F401 - the whole schema
from app.core.config import get_settings
from app.core.db import create_engine, create_session_factory, utcnow
from app.modules.journals.models import Journal, Section
from app.modules.publishing.models import Issue, IssueStatus, PublishedArticle
from app.modules.submissions.models import Contributor, Publication, Submission

ISSUE_SIZE = 20
STAGES = [("submission", "queued"), ("review", "queued"), ("copyediting", "queued"), ("production", "queued")]
WORDS = (
    "soil carbon grazing steppe irrigation wheat water drought climate nitrogen yield erosion pasture "
    "livestock remote sensing salinity groundwater forest policy farm economics model survey"
).split()


async def main(manuscripts: int, published: int) -> None:
    settings = get_settings()
    if settings.environment == "production":
        raise SystemExit("Refusing to fill a production database with test data.")
    engine = create_engine(settings.database_url, pool_size=2)
    async with create_session_factory(engine)() as db:
        journal = await db.scalar(select(Journal).where(Journal.slug == settings.journal_slug))
        if journal is None:
            raise SystemExit("Run seed-demo first.")
        sections = (await db.scalars(select(Section).where(Section.journal_id == journal.id))).all()
        submitter = await db.scalar(text("SELECT id FROM users WHERE email = 'author@example.org'"))
        start = await db.scalar(select(func.count()).select_from(Submission))
        now = utcnow()
        rng = random.Random(42)
        for n in range(manuscripts):
            stage, status = STAGES[n % len(STAGES)]
            if n % 10 == 9:
                status = "declined"
            submitted = now - timedelta(minutes=rng.randint(1, 365 * 24 * 60))
            submission = Submission(
                journal_id=journal.id,
                section_id=rng.choice(sections).id,
                submitter_id=submitter,
                number=f"LOAD-{submitted.year}-{start + n + 1:05d}",
                stage=stage,
                status=status,
                submitted_at=submitted,
                checklist_confirmed=[],
            )
            title = " ".join(rng.sample(WORDS, 6)).capitalize()
            publication = Publication(
                version=1,
                status="queued",
                title=title,
                abstract=" ".join(rng.choices(WORDS, k=180)),
                keywords=rng.sample(WORDS, 4),
            )
            publication.contributors = [
                Contributor(
                    position=i,
                    given_name=f"Author{i}",
                    family_name=f"Load{n}",
                    email=f"load{n}.{i}@example.org",
                    affiliation="Load Test University",
                    is_corresponding=i == 0,
                )
                for i in range(rng.randint(1, 5))
            ]
            submission.publications = [publication]
            submission.participants = []
            db.add(submission)
            if n % 200 == 199:
                await db.flush()
        await db.flush()

        model = await db.scalar(select(PublishedArticle).order_by(PublishedArticle.id).limit(1))
        if published and model is None:
            raise SystemExit("Publish one article first (copies of it fill the read model).")
        if published and model is not None:
            targets = (
                await db.scalars(
                    select(Submission)
                    .where(Submission.number.like("LOAD-%"))
                    .order_by(Submission.id.desc())
                    .limit(published)
                )
            ).all()
            # Back issues of a realistic size, so tables of contents are as long as a real journal's.
            issues = []
            for k in range((len(targets) + ISSUE_SIZE - 1) // ISSUE_SIZE):
                issue = Issue(
                    journal_id=journal.id,
                    volume=900 + k // 2,
                    number=str(k % 2 + 1),
                    year=now.year - 1 - k // 2,
                    title="",
                    status=IssueStatus.PUBLISHED,
                    published_at=now - timedelta(days=180 * (k + 1)),
                )
                db.add(issue)
                issues.append(issue)
            await db.flush()
            for n, submission in enumerate(targets):
                data = dict(model.data)
                data["slug"] = f"load-{submission.id}"
                data["title"] = submission.publication.title
                data["abstract"] = submission.publication.abstract
                data["keywords"] = submission.publication.keywords
                db.add(
                    PublishedArticle(
                        journal_id=journal.id,
                        submission_id=submission.id,
                        publication_id=submission.publication.id,
                        issue_id=issues[n // ISSUE_SIZE].id,
                        section_id=submission.section_id,
                        slug=data["slug"],
                        doi=None,
                        title=data["title"],
                        position=10000 + n,
                        published_at=now - timedelta(days=n % 365),
                        updated_at=now,
                        data=data,
                        search_vector=func.to_tsvector(
                            text("'english'::regconfig"), f"{data['title']} {' '.join(data['keywords'])} {data['abstract']}"
                        ),
                    )
                )
        await db.commit()
        await db.execute(text("ANALYZE"))
        await db.commit()
    await engine.dispose()
    print(f"Added {manuscripts} manuscripts and {published} published copies.")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    parser.add_argument("--manuscripts", type=int, default=2000)
    parser.add_argument("--published", type=int, default=500)
    args = parser.parse_args()
    asyncio.run(main(args.manuscripts, args.published))
