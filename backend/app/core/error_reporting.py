"""Error reports to Sentry, without personal data (§17-18 of the architecture).

Off unless JPS_SENTRY_DSN is set. Reports keep the exception and its stack, but no request bodies,
headers, cookies, query strings, local variables or user details: those may hold names, e-mails,
manuscripts or reviews.
"""

from __future__ import annotations

from typing import Any

from app.core.config import Settings


def scrub(event: dict[str, Any], _hint: dict[str, Any]) -> dict[str, Any]:
    request = event.get("request")
    if isinstance(request, dict):
        url = str(request.get("url", "")).split("?", 1)[0]
        event["request"] = {"method": request.get("method"), "url": url}
    event.pop("user", None)
    for crumb in (event.get("breadcrumbs") or {}).get("values", []):
        crumb.pop("data", None)
    return event


def configure_error_reporting(settings: Settings, component: str) -> bool:
    """Returns whether reports are sent."""
    if settings.sentry_dsn is None:
        return False
    import sentry_sdk

    sentry_sdk.init(
        dsn=settings.sentry_dsn.get_secret_value(),
        environment=settings.environment,
        server_name=component,
        send_default_pii=False,
        include_local_variables=False,
        max_request_body_size="never",
        traces_sample_rate=0.0,
        before_send=scrub,  # type: ignore[arg-type]
    )
    return True
