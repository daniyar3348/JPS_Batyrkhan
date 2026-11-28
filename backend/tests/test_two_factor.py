"""Stage 7: two-factor sign-in with an authenticator app, and the roles that wait for it."""

from __future__ import annotations

import argparse
import typing
from datetime import timedelta
from typing import Any
from urllib.parse import parse_qs, urlparse

import pytest
from fastapi import FastAPI
from httpx import ASGITransport, AsyncClient
from sqlalchemy import select, update

from app.core import totp
from app.core.config import RoleName, Settings
from app.core.db import utcnow
from app.core.security import seal, unseal
from app.modules.identity.models import User, UserToken
from app.modules.journals.permissions import Role
from tests.conftest import PASSWORD, ClientFactory, UserFactory, problem


def code_now(secret: str, *, offset: int = 0) -> str:
    return totp.code_at(secret, totp.step_of(utcnow()) + offset)


async def turn_on(http: AsyncClient) -> tuple[str, list[str]]:
    setup = await http.post("/api/v1/me/two-factor/setup")
    assert setup.status_code == 200, setup.text
    secret = setup.json()["secret"]
    query = parse_qs(urlparse(setup.json()["otpauth_uri"]).query)
    assert query["secret"] == [secret] and query["issuer"] == ["Test Journal"]
    wrong = await http.post("/api/v1/me/two-factor/enable", json={"code": "000000"})
    if code_now(secret) != "000000":
        assert problem(wrong)["code"] == "invalid_code"
    enabled = await http.post("/api/v1/me/two-factor/enable", json={"code": code_now(secret)})
    assert enabled.status_code == 200, enabled.text
    return secret, enabled.json()["codes"]


def browser(app: FastAPI) -> AsyncClient:
    return AsyncClient(transport=ASGITransport(app=app), base_url="http://testserver")


async def password_step(http: AsyncClient, email: str) -> str:
    first = await http.post("/api/v1/auth/login", json={"email": email, "password": PASSWORD})
    assert first.status_code == 200, first.text
    body = first.json()
    assert body["two_factor_required"] is True and "csrf_token" not in body
    assert "jps_session" not in http.cookies
    ticket: str = body["ticket"]
    return ticket


def test_the_role_names_in_the_settings_are_the_journal_roles():
    assert set(typing.get_args(RoleName)) == {role.value for role in Role}


def test_sealed_secrets_need_the_same_key():
    sealed = seal("JBSWY3DPEHPK3PXP", key="k" * 40)
    assert "JBSWY3DPEHPK3PXP" not in sealed
    assert unseal(sealed, key="k" * 40) == "JBSWY3DPEHPK3PXP"
    assert unseal(sealed, key="other" * 8) is None


def test_production_requires_two_factor_for_administrators(settings: Settings):
    production: dict[str, Any] = {
        "environment": "production",
        "cookie_secure": True,
        "email_backend": "smtp",
        "secret_key": "s" * 40,
        "storage_backend": "s3",
        "similarity_provider": "disabled",
        "api_docs_enabled": False,
        "crossref_mode": "test",
    }
    with pytest.raises(ValueError, match="TWO_FACTOR_REQUIRED_ROLES"):
        Settings(_env_file=None, **production)
    Settings(_env_file=None, two_factor_required_roles=["admin"], **production)


async def test_sign_in_with_a_code_after_the_password(
    app: FastAPI, make_user: UserFactory, signed_in: ClientFactory, outbox, run_jobs, db
):
    await make_user("ed@example.org", [Role.EDITOR_IN_CHIEF])
    first = await signed_in("ed@example.org")
    other_device = await signed_in("ed@example.org")
    secret, recovery = await turn_on(first)
    assert len(recovery) == 10 and len(set(recovery)) == 10
    status = (await first.get("/api/v1/me/two-factor")).json()
    assert status["enabled"] is True and status["recovery_codes_left"] == 10
    assert (await first.get("/api/v1/me")).json()["user"]["two_factor_enabled"] is True
    # Sessions opened with the password alone end; this one goes on.
    assert (await other_device.get("/api/v1/me")).status_code == 401
    await run_jobs()
    assert any("turned on" in m.subject for m in outbox if m.to == "ed@example.org")

    # The key is not stored as it is.
    stored = await db.scalar(select(User.totp_secret).where(User.email == "ed@example.org"))
    assert stored and secret not in stored

    async with browser(app) as http:
        ticket = await password_step(http, "ed@example.org")
        wrong = await http.post("/api/v1/auth/login/two-factor", json={"ticket": ticket, "code": "123456"})
        if code_now(secret) != "123456":
            assert problem(wrong)["code"] == "invalid_code"
        # The code that turned it on was used up already; the next period's code works (clocks drift).
        signed = await http.post(
            "/api/v1/auth/login/two-factor", json={"ticket": ticket, "code": code_now(secret, offset=1)}
        )
        assert signed.status_code == 200, signed.text
        assert signed.json()["roles"] == ["editor_in_chief"]
        assert (await http.get("/api/v1/me")).status_code == 200
        # A ticket works once; a code works once.
        again = await http.post(
            "/api/v1/auth/login/two-factor", json={"ticket": ticket, "code": code_now(secret, offset=1)}
        )
        assert problem(again)["code"] == "invalid_token"

    async with browser(app) as http:
        ticket = await password_step(http, "ed@example.org")
        replay = await http.post(
            "/api/v1/auth/login/two-factor", json={"ticket": ticket, "code": code_now(secret, offset=1)}
        )
        assert problem(replay)["code"] == "invalid_code"
        # A recovery code works once, written as it was shown or not.
        used = await http.post(
            "/api/v1/auth/login/two-factor",
            json={"ticket": ticket, "code": recovery[0].upper().replace("-", " ")},
        )
        assert used.status_code == 200, used.text
        assert (await http.get("/api/v1/me/two-factor")).json()["recovery_codes_left"] == 9

    async with browser(app) as http:
        ticket = await password_step(http, "ed@example.org")
        reused = await http.post(
            "/api/v1/auth/login/two-factor", json={"ticket": ticket, "code": recovery[0]}
        )
        assert problem(reused)["code"] == "invalid_code"


async def test_wrong_codes_lock_the_account_and_a_right_password_does_not_reset_the_count(
    app: FastAPI, make_user: UserFactory, signed_in: ClientFactory, settings: Settings
):
    await make_user("ed@example.org", [Role.EDITOR_IN_CHIEF])
    secret, _ = await turn_on(await signed_in("ed@example.org"))
    wrong = "111111" if code_now(secret) != "111111" else "222222"
    for attempt in range(settings.login_max_failures):
        async with browser(app) as http:
            ticket = await password_step(http, "ed@example.org")
            refused = await http.post("/api/v1/auth/login/two-factor", json={"ticket": ticket, "code": wrong})
            expected = "account_locked" if attempt == settings.login_max_failures - 1 else "invalid_code"
            assert problem(refused)["code"] == expected
    async with AsyncClient(transport=ASGITransport(app=app), base_url="http://testserver") as http:
        locked = await http.post("/api/v1/auth/login", json={"email": "ed@example.org", "password": PASSWORD})
        assert problem(locked)["code"] == "account_locked"


async def test_a_password_reset_does_not_skip_the_code(
    app: FastAPI, make_user: UserFactory, signed_in: ClientFactory, outbox, run_jobs
):
    await make_user("ed@example.org", [Role.EDITOR_IN_CHIEF])
    secret, _ = await turn_on(await signed_in("ed@example.org"))
    async with AsyncClient(transport=ASGITransport(app=app), base_url="http://testserver") as http:
        await http.post("/api/v1/auth/password-reset", json={"email": "ed@example.org"})
        await run_jobs()
        mail = next(m for m in reversed(outbox) if m.to == "ed@example.org" and "reset" in m.subject.lower())
        token = mail.text.split("token=", 1)[1].split()[0]
        reset = await http.post(
            "/api/v1/auth/password-reset/confirm", json={"token": token, "password": "a-new-long-password"}
        )
        assert reset.status_code == 200 and reset.json()["two_factor_required"] is True
        assert (await http.get("/api/v1/me")).status_code == 401
        signed = await http.post(
            "/api/v1/auth/login/two-factor",
            json={"ticket": reset.json()["ticket"], "code": code_now(secret, offset=1)},
        )
        assert signed.status_code == 200, signed.text


async def test_roles_that_need_it_wait_until_it_is_on(
    app: FastAPI,
    make_user: UserFactory,
    signed_in: ClientFactory,
    admin: AsyncClient,
    settings: Settings,
    monkeypatch: pytest.MonkeyPatch,
):
    monkeypatch.setattr(settings, "two_factor_required_roles", ["admin", "editor_in_chief"])
    await make_user("ed@example.org", [Role.EDITOR_IN_CHIEF, Role.AUTHOR])
    editor = await signed_in("ed@example.org")
    me = (await editor.get("/api/v1/me")).json()
    assert me["roles"] == ["author"] and me["roles_awaiting_two_factor"] == ["editor_in_chief"]
    assert (await editor.get("/api/v1/submissions/editorial")).status_code == 403
    assert (await editor.get("/api/v1/me/two-factor")).json()["required"] is True
    # The administrator signed in before the rule: their roles wait too.
    assert (await admin.get("/api/v1/users")).status_code == 403

    secret, _ = await turn_on(editor)
    me = (await editor.get("/api/v1/me")).json()
    assert me["roles"] == ["author", "editor_in_chief"] and me["roles_awaiting_two_factor"] == []
    assert (await editor.get("/api/v1/submissions/editorial")).status_code == 200

    # Turning it off needs the password, and the role waits again.
    refused = await editor.post("/api/v1/me/two-factor/disable", json={"password": "wrong-password"})
    assert problem(refused)["code"] == "wrong_password"
    assert (
        await editor.post("/api/v1/me/two-factor/disable", json={"password": PASSWORD})
    ).status_code == 204
    assert (await editor.get("/api/v1/me")).json()["roles_awaiting_two_factor"] == ["editor_in_chief"]
    assert secret


async def test_an_administrator_can_reset_it_for_a_lost_phone(
    app: FastAPI, make_user: UserFactory, signed_in: ClientFactory, admin: AsyncClient, outbox, run_jobs
):
    user = await make_user("ed@example.org", [Role.EDITOR_IN_CHIEF])
    editor = await signed_in("ed@example.org")
    _, codes = await turn_on(editor)
    renewed = await editor.post("/api/v1/me/two-factor/recovery-codes", json={"password": PASSWORD})
    assert renewed.status_code == 200 and set(renewed.json()["codes"]).isdisjoint(codes)

    member = (await admin.get(f"/api/v1/users/{user.id}")).json()
    assert member["two_factor_enabled"] is True
    reset = await admin.delete(f"/api/v1/users/{user.id}/two-factor")
    assert reset.status_code == 200 and reset.json()["two_factor_enabled"] is False
    assert (await editor.get("/api/v1/me")).status_code == 401  # signed out everywhere
    assert problem(await admin.delete(f"/api/v1/users/{user.id}/two-factor"))["code"] == "two_factor_disabled"
    await run_jobs()
    assert any("Ada Admin turned off" in m.text for m in outbox if m.to == "ed@example.org")
    # Signing in now takes the password alone, until it is set up again.
    again = await signed_in("ed@example.org")
    assert (await again.get("/api/v1/me")).json()["user"]["two_factor_enabled"] is False
    log = (
        await admin.get("/api/v1/audit-events", params={"entity_type": "user", "entity_id": user.id})
    ).json()
    assert "user.two_factor_reset" in [e["action"] for e in log["items"]]


async def test_an_old_ticket_expires(app: FastAPI, make_user: UserFactory, signed_in: ClientFactory, db):
    await make_user("ed@example.org", [Role.EDITOR_IN_CHIEF])
    secret, _ = await turn_on(await signed_in("ed@example.org"))
    async with browser(app) as http:
        ticket = await password_step(http, "ed@example.org")
        await db.execute(update(UserToken).values(expires_at=utcnow() - timedelta(seconds=1)))
        await db.commit()
        late = await http.post(
            "/api/v1/auth/login/two-factor", json={"ticket": ticket, "code": code_now(secret, offset=1)}
        )
        assert problem(late)["code"] == "invalid_token"


async def test_the_server_command_turns_it_off_when_nobody_can_sign_in(
    app: FastAPI,
    make_user: UserFactory,
    signed_in: ClientFactory,
    settings: Settings,
    monkeypatch: pytest.MonkeyPatch,
    capsys: pytest.CaptureFixture[str],
):
    """The only administrator lost their phone, or JPS_SECRET_KEY changed and no key opens any more."""
    from app import cli

    await make_user("boss@example.org", [Role.ADMIN])
    await turn_on(await signed_in("boss@example.org"))
    monkeypatch.setattr(cli, "get_settings", lambda: settings)
    await cli.reset_two_factor(argparse.Namespace(email=None, all=True))
    assert "boss@example.org: two-factor sign-in turned off" in capsys.readouterr().out
    async with browser(app) as http:
        again = await http.post(
            "/api/v1/auth/login", json={"email": "boss@example.org", "password": PASSWORD}
        )
        assert again.status_code == 200 and "csrf_token" in again.json()
    with pytest.raises(SystemExit):
        await cli.reset_two_factor(argparse.Namespace(email="nobody@example.org", all=False))
