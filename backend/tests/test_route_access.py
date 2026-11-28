"""Every endpoint needs a signed-in user unless it is public on purpose.

The test walks all endpoints of the API (from its OpenAPI description), so a new endpoint that forgets
its permission check fails here instead of leaking data in production.
"""

from __future__ import annotations

import re

from fastapi import FastAPI
from httpx import AsyncClient

# Public on purpose. Adding to this list is a decision about what strangers may see or do.
PUBLIC = {
    # Readers, the journal's site, harvesters.
    "GET /public/v1/journal",
    "GET /public/v1/issues",
    "GET /public/v1/issues/current",
    "GET /public/v1/issues/{issue_id}",
    "GET /public/v1/issues/{volume}/{number}",
    "GET /public/v1/articles",
    "GET /public/v1/articles/{slug}",
    "GET /public/v1/search",
    "GET /public/v1/sections",
    "GET /public/v1/galleys/{galley_id}/download",
    "GET /public/v1/pages",
    "GET /public/v1/pages/{slug}",
    "GET /public/v1/announcements",
    "GET /public/v1/announcements/{announcement_id}",
    "GET /oai",
    "POST /oai",
    "GET /health",
    "GET /ready",
    # Before a person has a session.
    "POST /api/v1/auth/login",
    "POST /api/v1/auth/login/two-factor",
    "POST /api/v1/auth/logout",
    "POST /api/v1/auth/register",
    "POST /api/v1/auth/password-reset",
    "POST /api/v1/auth/password-reset/confirm",
    "POST /api/v1/auth/verify-email",
    # What a link from an e-mail (invitation, password reset) is for, before using it.
    "POST /api/v1/auth/token-info",
    # Says whether someone is signed in (401 when not).
    "GET /api/v1/me",
}


def operations(app: FastAPI) -> list[tuple[str, str]]:
    return [
        (method.upper(), path)
        for path, item in app.openapi()["paths"].items()
        for method in item
        if method in ("get", "post", "put", "patch", "delete")
    ]


def concrete(path: str) -> str:
    return re.sub(r"\{[^}]+\}", "1", path)


async def test_endpoints_need_sign_in(app: FastAPI, client: AsyncClient):
    leaks = []
    checked = 0
    for method, path in operations(app):
        if f"{method} {path}" in PUBLIC:
            continue
        response = await client.request(method, concrete(path), json={})
        checked += 1
        # 401: not signed in. Nothing else may happen to a stranger.
        if response.status_code != 401:
            leaks.append(f"{method} {path} -> {response.status_code}")
    assert checked > 120
    assert leaks == [], "\n".join(leaks)


async def test_the_public_endpoints_are_the_listed_ones(app: FastAPI):
    """Public endpoints are /public/v1, OAI-PMH, health checks and the steps before signing in."""
    anonymous = {
        f"{method} {path}"
        for method, path in operations(app)
        if path.startswith(("/public/", "/oai", "/health", "/ready", "/api/v1/auth/"))
    } | {"GET /api/v1/me"}
    assert anonymous == PUBLIC
