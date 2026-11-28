"""Stage 7: problems found in the security review before launch, each kept fixed by a test."""

from __future__ import annotations

from fastapi import FastAPI
from httpx import ASGITransport, AsyncClient

from app.modules.journals.permissions import Role
from tests.conftest import problem
from tests.manuscripts import PDF, complete_draft, upload
from tests.test_payments import desk  # noqa: F401 - the finance desk fixture
from tests.test_review_workflow import (  # noqa: F401 - the office fixture
    ANSWERS,
    Office,
    invite,
    office,
    send_to_review,
    workflow,
)

REGISTRATION = {
    "password": "some-long-password-1",
    "given_name": "Mallory",
    "accept_privacy_policy": True,
    "accept_cross_border_transfer": True,
}


async def test_an_unconfirmed_address_gives_no_access_to_a_manuscript(
    app: FastAPI, author: AsyncClient, sections, run_jobs, outbox
):
    """Anyone can register with a co-author's address; only confirming it proves it is theirs."""
    draft = await complete_draft(author, sections["ART"].id, run_jobs)
    sid = draft["id"]
    await author.post(
        f"/api/v1/submissions/{sid}/contributors",
        json={
            "given_name": "Bota",
            "family_name": "Coauthor",
            "email": "bota@uni.example",
            "affiliation": "KBTU",
        },
    )
    assert (await author.post(f"/api/v1/submissions/{sid}/submit")).status_code == 200

    async with AsyncClient(transport=ASGITransport(app=app), base_url="http://testserver") as stranger:
        registered = await stranger.post(
            "/api/v1/auth/register", json={**REGISTRATION, "email": "bota@uni.example"}
        )
        assert registered.status_code == 201 and registered.json()["user"]["email_verified"] is False
        stranger.headers["X-CSRF-Token"] = registered.json()["csrf_token"]
        assert (await stranger.get(f"/api/v1/submissions/{sid}")).status_code == 404
        assert (await stranger.get("/api/v1/submissions")).json()["items"] == []
        refused = await stranger.post(f"/api/v1/submissions/{sid}/withdraw", json={"reason": "gone"})
        assert refused.status_code == 404

        # The real co-author confirms the address from the e-mail: now they see their manuscript.
        await run_jobs()
        link = next(m for m in outbox if m.to == "bota@uni.example" and "verify" in m.text.lower())
        token = link.text.split("token=", 1)[1].split()[0]
        assert (await stranger.post("/api/v1/auth/verify-email", json={"token": token})).status_code == 200
        seen = await stranger.get(f"/api/v1/submissions/{sid}")
        assert seen.status_code == 200 and seen.json()["viewer"]["is_author"] is True


async def test_file_names_do_not_cross_the_blind(
    app: FastAPI, make_user, signed_in, author: AsyncClient, sections, run_jobs
):
    reviewer_user = await make_user("rev@example.org", [Role.REVIEWER])
    await make_user("chief@example.org", [Role.EDITOR_IN_CHIEF])
    chief = await signed_in("chief@example.org")
    reviewer = await signed_in("rev@example.org")
    draft = await complete_draft(author, sections["ART"].id, run_jobs)
    sid = draft["id"]
    await upload(author, sid, "Asel_Author_NU_2026.pdf", PDF, genre="supplementary")
    title_page = await upload(author, sid, "title.pdf", PDF, genre="title_page")
    await run_jobs()
    assert (await author.post(f"/api/v1/submissions/{sid}/submit")).status_code == 200
    preview = (
        await chief.post(f"/api/v1/submissions/{sid}/decisions/preview", json={"decision": "send_to_review"})
    ).json()
    ids = [f["id"] for f in preview["candidate_files"]]

    # The title page names the authors: it cannot go to double-blind reviewers.
    refused = await chief.post(
        f"/api/v1/submissions/{sid}/decisions", json={"decision": "send_to_review", "review_file_ids": ids}
    )
    assert problem(refused)["code"] == "file_names_authors"
    ids.remove(title_page["id"])
    sent = await chief.post(
        f"/api/v1/submissions/{sid}/decisions", json={"decision": "send_to_review", "review_file_ids": ids}
    )
    assert sent.status_code == 201, sent.text
    await run_jobs()

    rounds = (await chief.get(f"/api/v1/submissions/{sid}/review-rounds")).json()
    invited = await chief.post(
        f"/api/v1/submissions/{sid}/review-rounds/{rounds[0]['id']}/reviewers",
        json={"reviewer_id": reviewer_user.id, "method": "double_blind"},
    )
    aid = invited.json()["id"]
    await reviewer.post(f"/api/v1/reviews/{aid}/accept", json={})
    names = [
        (f["name"], f["original_name"])
        for f in (await reviewer.get(f"/api/v1/reviews/{aid}")).json()["files"]
    ]
    assert sorted(names) == [("Manuscript.pdf", "Manuscript.pdf"), ("Supplementary.pdf", "Supplementary.pdf")]
    assert (await reviewer.get(f"/api/v1/reviews/{aid}")).json()["manuscript"]["comments_for_editor"] is None

    # The reviewer's attachment reaches the authors under a neutral name.
    ticket = await reviewer.post(
        f"/api/v1/reviews/{aid}/files/uploads",
        json={"file_name": "Ruslan_Reviewer_comments.pdf", "size": len(PDF), "genre": "supplementary"},
    )
    target = ticket.json()["upload"]
    await reviewer.request(target["method"], target["url"], content=PDF, headers=target["headers"])
    await reviewer.post(f"/api/v1/reviews/{aid}/files/{ticket.json()['file']['id']}/complete")
    await run_jobs()
    await reviewer.post(
        f"/api/v1/reviews/{aid}/submit",
        json={"answers": ANSWERS, "recommendation": "accept", "comments_for_author": "See the file."},
    )
    await chief.post(f"/api/v1/submissions/{sid}/decisions", json={"decision": "accept"})
    [review] = (await author.get(f"/api/v1/submissions/{sid}/workflow")).json()["rounds"][0][
        "reviews_for_author"
    ]
    assert [(a["name"], a["original_name"]) for a in review["attachments"]] == [
        ("Reviewer attachment 1.pdf", "Reviewer attachment 1.pdf")
    ]


async def test_an_editor_who_leaves_keeps_no_power_over_their_manuscripts(office: Office, admin: AsyncClient):  # noqa: F811
    assert (await office.editor.get(office.url())).json()["viewer"]["can_decide"] is True
    changed = await admin.put(f"/api/v1/users/{office.editor_user.id}/roles", json={"roles": ["author"]})
    assert changed.status_code == 200, changed.text
    assert (await office.editor.get(office.url())).status_code == 404
    decided = await office.editor.post(office.url("/decisions"), json={"decision": "send_to_review"})
    assert decided.status_code == 404


async def test_reviews_still_open_are_cancelled_when_the_editor_decides(office: Office, run_jobs):  # noqa: F811
    view = await send_to_review(office, run_jobs)
    round_id = view["rounds"][0]["id"]
    aid = (await invite(office, round_id, office.reviewer_user.id))["id"]
    await office.reviewer.post(f"/api/v1/reviews/{aid}/accept", json={})
    decided = await office.chief.post(office.url("/decisions"), json={"decision": "request_revisions"})
    assert decided.status_code == 201, decided.text
    late = await office.reviewer.post(
        f"/api/v1/reviews/{aid}/submit",
        json={"answers": ANSWERS, "recommendation": "accept", "comments_for_author": "Late."},
    )
    assert late.status_code in (404, 409)
    assert (await workflow(office.author, office))["rounds"][0]["reviews_for_author"] == []


async def test_a_checked_file_cannot_be_replaced_through_its_upload_link(
    author: AsyncClient, sections, run_jobs
):
    draft = (await author.post("/api/v1/submissions", json={"section_id": sections["ART"].id})).json()
    sid = draft["id"]
    ticket = await author.post(
        f"/api/v1/submissions/{sid}/files/uploads",
        json={"file_name": "paper.pdf", "size": len(PDF), "genre": "manuscript"},
    )
    target = ticket.json()["upload"]
    fid = ticket.json()["file"]["id"]
    assert (
        await author.request("PUT", target["url"], content=PDF, headers=target["headers"])
    ).status_code == 204
    await author.post(f"/api/v1/submissions/{sid}/files/{fid}/complete")
    await run_jobs()
    files = (await author.get(f"/api/v1/submissions/{sid}")).json()["files"]
    assert files[0]["status"] == "ready"
    executable = (b"MZ" + b"\x00" * len(PDF))[: len(PDF)]
    await author.request("PUT", target["url"], content=executable, headers=target["headers"])
    redirect = await author.get(files[0]["download_url"])
    assert (await author.get(redirect.headers["location"])).content == PDF


async def test_a_checkout_asks_only_for_what_is_still_owed(desk):  # noqa: F811
    """A waiver granted while a card payment is open cancels it; a new one asks for the rest of the total."""
    invoice = (await desk.accept())["invoices"][0]
    url = f"/api/v1/payments/invoices/{invoice['id']}"
    stale = await desk.author.post(f"{url}/checkout", json={"method": "card"})
    assert stale.status_code == 200, stale.text
    await desk.author.post(desk.url("/waiver-requests"), json={"percent": 50, "reason": "Student author"})
    [waiver] = (await desk.finance.get("/api/v1/payments/waiver-requests")).json()
    await desk.finance.post(
        f"/api/v1/payments/waiver-requests/{waiver['id']}/decision", json={"approve": True}
    )
    billing = (await desk.billing())["invoices"][0]
    assert billing["total"] == "56000.00"
    by_id = {p["id"]: p for p in billing["payments"]}
    assert by_id[stale.json()["payment_id"]]["status"] == "cancelled"

    # Part came by bank transfer; the card is charged only the remainder.
    await desk.finance.post(
        f"{url}/transfers", json={"amount": "6000.00", "reference": "PP-1", "paid_on": "2026-11-20"}
    )
    fresh = await desk.author.post(f"{url}/checkout", json={"method": "card"})
    payment = next(
        p for p in (await desk.billing())["invoices"][0]["payments"] if p["id"] == fresh.json()["payment_id"]
    )
    assert payment["amount"] == "50000.00"
