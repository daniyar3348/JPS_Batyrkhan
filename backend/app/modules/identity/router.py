"""Sign-up, sign-in, sessions, the current user's profile, and e-mailed links."""

from __future__ import annotations

import math
from datetime import datetime

from fastapi import APIRouter, Depends, Response
from sqlalchemy.ext.asyncio import AsyncSession

from app.core.config import Settings
from app.core.db import utcnow
from app.core.deps import get_db, get_settings
from app.core.errors import TooManyRequests, Unauthorized, ValidationFailed
from app.modules.audit.service import AuditService
from app.modules.identity.deps import CurrentAuth, get_current_auth, get_identity_service
from app.modules.identity.models import AuthSession, TokenKind, User
from app.modules.identity.schemas import (
    ChangePasswordIn,
    CodeIn,
    EmailIn,
    LoginIn,
    PasswordIn,
    PasswordResetConfirmIn,
    ProfileUpdate,
    RecoveryCodesOut,
    RegisterIn,
    TokenIn,
    TokenInfoOut,
    TwoFactorChallengeOut,
    TwoFactorLoginIn,
    TwoFactorOut,
    TwoFactorSetupOut,
    UserOut,
)
from app.modules.identity.service import IdentityService, LoginResult
from app.modules.journals.deps import (
    Principal,
    get_current_journal,
    get_journal_service,
    get_principal,
    usable_roles,
)
from app.modules.journals.models import Journal
from app.modules.journals.permissions import capabilities_for
from app.modules.journals.schemas import MeOut
from app.modules.journals.service import JournalService

router = APIRouter(tags=["account"])


def _set_session_cookie(response: Response, settings: Settings, token: str, expires_at: datetime) -> None:
    response.set_cookie(
        settings.session_cookie_name,
        token,
        max_age=max(0, int((expires_at - utcnow()).total_seconds())),
        httponly=True,
        secure=settings.cookie_secure,
        samesite="lax",
        path="/",
    )


def _clear_session_cookie(response: Response, settings: Settings) -> None:
    response.delete_cookie(
        settings.session_cookie_name, httponly=True, secure=settings.cookie_secure, samesite="lax", path="/"
    )


async def _me(
    journals: JournalService, journal: Journal, user: User, session: AuthSession, settings: Settings
) -> MeOut:
    roles, waiting = usable_roles(user, await journals.roles_of(journal.id, user.id), settings)
    return MeOut(
        user=UserOut.of(user),
        roles=sorted(roles),
        capabilities=sorted(capabilities_for(roles)),
        csrf_token=session.csrf_token,
        roles_awaiting_two_factor=sorted(waiting),
    )


def _refused(result: LoginResult, message: str, code: str) -> Exception:
    if result.locked_until is not None:
        seconds = max(1, math.ceil((result.locked_until - utcnow()).total_seconds()))
        return TooManyRequests(
            f"Too many failed attempts. Try again in {math.ceil(seconds / 60)} minutes.",
            code="account_locked",
            headers={"Retry-After": str(seconds)},
        )
    return Unauthorized(message, code=code)


async def _sign_in(
    response: Response,
    user: User,
    *,
    db: AsyncSession,
    settings: Settings,
    identity: IdentityService,
    journals: JournalService,
    journal: Journal,
) -> MeOut:
    session, token = await identity.create_session(user)
    await db.commit()
    _set_session_cookie(response, settings, token, session.expires_at)
    return await _me(journals, journal, user, session, settings)


async def _sign_in_or_ask_for_code(
    response: Response,
    user: User,
    *,
    db: AsyncSession,
    settings: Settings,
    identity: IdentityService,
    journals: JournalService,
    journal: Journal,
) -> MeOut | TwoFactorChallengeOut:
    if user.totp_enabled_at is not None:
        ticket = await identity.start_two_factor(user)
        await db.commit()
        return TwoFactorChallengeOut(ticket=ticket)
    return await _sign_in(
        response, user, db=db, settings=settings, identity=identity, journals=journals, journal=journal
    )


@router.post("/auth/register", status_code=201)
async def register(
    data: RegisterIn,
    response: Response,
    db: AsyncSession = Depends(get_db),
    settings: Settings = Depends(get_settings),
    identity: IdentityService = Depends(get_identity_service),
    journals: JournalService = Depends(get_journal_service),
    journal: Journal = Depends(get_current_journal),
) -> MeOut:
    """Create an account (author, optionally reviewer) and sign in. A confirmation e-mail is sent."""
    user = await journals.register_member(journal, data)
    return await _sign_in(
        response, user, db=db, settings=settings, identity=identity, journals=journals, journal=journal
    )


@router.post("/auth/login")
async def login(
    data: LoginIn,
    response: Response,
    db: AsyncSession = Depends(get_db),
    settings: Settings = Depends(get_settings),
    identity: IdentityService = Depends(get_identity_service),
    journals: JournalService = Depends(get_journal_service),
    journal: Journal = Depends(get_current_journal),
) -> MeOut | TwoFactorChallengeOut:
    """Sign in. With two-factor sign-in on, the answer is a ticket for the second step instead."""
    result = await identity.authenticate(data.email, data.password)
    if result.user is None:
        await db.commit()  # keep the failed-attempt counter
        raise _refused(result, "The e-mail address or password is incorrect.", "invalid_credentials")
    return await _sign_in_or_ask_for_code(
        response, result.user, db=db, settings=settings, identity=identity, journals=journals, journal=journal
    )


@router.post("/auth/login/two-factor")
async def login_two_factor(
    data: TwoFactorLoginIn,
    response: Response,
    db: AsyncSession = Depends(get_db),
    settings: Settings = Depends(get_settings),
    identity: IdentityService = Depends(get_identity_service),
    journals: JournalService = Depends(get_journal_service),
    journal: Journal = Depends(get_current_journal),
) -> MeOut:
    """The second step: the six-digit code from the authenticator app, or a recovery code."""
    result = await identity.complete_two_factor(data.ticket, data.code)
    if result.user is None:
        await db.commit()
        raise _refused(result, "The code is not correct.", "invalid_code")
    return await _sign_in(
        response, result.user, db=db, settings=settings, identity=identity, journals=journals, journal=journal
    )


@router.post("/auth/logout", status_code=204)
async def logout(
    response: Response,
    auth: CurrentAuth = Depends(get_current_auth),
    db: AsyncSession = Depends(get_db),
    settings: Settings = Depends(get_settings),
    identity: IdentityService = Depends(get_identity_service),
) -> None:
    await identity.revoke_session(auth.session.id)
    await db.commit()
    _clear_session_cookie(response, settings)


@router.post("/auth/verify-email")
async def verify_email(
    data: TokenIn,
    db: AsyncSession = Depends(get_db),
    identity: IdentityService = Depends(get_identity_service),
) -> UserOut:
    user = await identity.verify_email(data.token)
    await db.commit()
    return UserOut.of(user)


@router.post("/auth/password-reset", status_code=202)
async def request_password_reset(
    data: EmailIn,
    db: AsyncSession = Depends(get_db),
    identity: IdentityService = Depends(get_identity_service),
    journal: Journal = Depends(get_current_journal),
) -> None:
    """Send a reset link if the address belongs to an account. The response is the same either way."""
    await identity.request_password_reset(data.email, journal_name=journal.name)
    await db.commit()


@router.post("/auth/token-info")
async def describe_token(
    data: TokenIn, identity: IdentityService = Depends(get_identity_service)
) -> TokenInfoOut:
    """Check an e-mailed link before showing its form, without using it up."""
    kind, user = await identity.describe_token(data.token)
    return TokenInfoOut(kind=kind, email=user.email, full_name=user.full_name)


@router.post("/auth/password-reset/confirm")
async def confirm_password_reset(
    data: PasswordResetConfirmIn,
    response: Response,
    db: AsyncSession = Depends(get_db),
    settings: Settings = Depends(get_settings),
    identity: IdentityService = Depends(get_identity_service),
    journals: JournalService = Depends(get_journal_service),
    journal: Journal = Depends(get_current_journal),
) -> MeOut | TwoFactorChallengeOut:
    """Set a password from a reset or invitation link and sign in (with the code, if two-factor sign-in is on)."""
    user, kind = await identity.complete_password_reset(
        data.token,
        data.password,
        accepted_consents=data.accept_privacy_policy and data.accept_cross_border_transfer,
        consent_version=journal.privacy_policy_version,
    )
    action = "user.invitation_accepted" if kind == TokenKind.INVITATION else "user.password_reset"
    await AuditService(db).record(action, "user", user.id, actor_id=user.id, journal_id=journal.id)
    return await _sign_in_or_ask_for_code(
        response, user, db=db, settings=settings, identity=identity, journals=journals, journal=journal
    )


@router.get("/me")
async def get_me(principal: Principal = Depends(get_principal)) -> MeOut:
    return MeOut(
        user=UserOut.of(principal.user),
        roles=sorted(principal.roles),
        capabilities=sorted(principal.capabilities),
        csrf_token=principal.session.csrf_token,
        roles_awaiting_two_factor=sorted(principal.roles_awaiting_two_factor),
    )


@router.patch("/me")
async def update_me(
    data: ProfileUpdate,
    principal: Principal = Depends(get_principal),
    db: AsyncSession = Depends(get_db),
    identity: IdentityService = Depends(get_identity_service),
) -> UserOut:
    user = await identity.update_profile(principal.user, data)
    await db.commit()
    return UserOut.of(user)


@router.post("/me/password", status_code=204)
async def change_password(
    data: ChangePasswordIn,
    principal: Principal = Depends(get_principal),
    db: AsyncSession = Depends(get_db),
    identity: IdentityService = Depends(get_identity_service),
) -> None:
    """Change the password and sign out every other session."""
    await identity.change_password(
        principal.user,
        current=data.current_password,
        new=data.new_password,
        keep_session_id=principal.session.id,
    )
    await AuditService(db).record(
        "user.password_changed",
        "user",
        principal.user.id,
        actor_id=principal.user.id,
        journal_id=principal.journal.id,
    )
    await db.commit()


@router.post("/me/email-verification", status_code=202)
async def resend_verification_email(
    principal: Principal = Depends(get_principal),
    db: AsyncSession = Depends(get_db),
    identity: IdentityService = Depends(get_identity_service),
) -> None:
    await identity.resend_verification_email(principal.user, journal_name=principal.journal.name)
    await db.commit()


# ---------------------------------------------------------------------- two-factor sign-in


def _two_factor(principal: Principal, settings: Settings) -> TwoFactorOut:
    user = principal.user
    required = bool(principal.roles_awaiting_two_factor) or (
        user.totp_enabled_at is not None
        and any(role in settings.two_factor_required_roles for role in principal.roles)
    )
    return TwoFactorOut(
        enabled=user.totp_enabled_at is not None,
        enabled_at=user.totp_enabled_at,
        recovery_codes_left=len(user.totp_recovery_hashes),
        required=required,
    )


@router.get("/me/two-factor")
async def get_two_factor(
    principal: Principal = Depends(get_principal), settings: Settings = Depends(get_settings)
) -> TwoFactorOut:
    return _two_factor(principal, settings)


@router.post("/me/two-factor/setup")
async def begin_two_factor_setup(
    principal: Principal = Depends(get_principal),
    db: AsyncSession = Depends(get_db),
    identity: IdentityService = Depends(get_identity_service),
) -> TwoFactorSetupOut:
    """A new key for the authenticator app. Nothing changes until a code from the app confirms it."""
    secret, uri = await identity.begin_two_factor_setup(principal.user, issuer=principal.journal.name)
    await db.commit()
    return TwoFactorSetupOut(secret=secret, otpauth_uri=uri)


@router.post("/me/two-factor/enable")
async def enable_two_factor(
    data: CodeIn,
    principal: Principal = Depends(get_principal),
    db: AsyncSession = Depends(get_db),
    identity: IdentityService = Depends(get_identity_service),
) -> RecoveryCodesOut:
    """Turn two-factor sign-in on with a code from the app. The recovery codes are shown only now."""
    codes = await identity.enable_two_factor(principal.user, data.code)
    # Other sessions were opened with the password alone.
    await identity.revoke_user_sessions(principal.user.id, keep_session_id=principal.session.id)
    await identity.notify_two_factor_change(
        principal.user, journal_name=principal.journal.name, on=True, by=None
    )
    await AuditService(db).record(
        "user.two_factor_enabled",
        "user",
        principal.user.id,
        actor_id=principal.user.id,
        journal_id=principal.journal.id,
    )
    await db.commit()
    return RecoveryCodesOut(codes=codes)


@router.post("/me/two-factor/recovery-codes")
async def new_recovery_codes(
    data: PasswordIn,
    principal: Principal = Depends(get_principal),
    db: AsyncSession = Depends(get_db),
    identity: IdentityService = Depends(get_identity_service),
) -> RecoveryCodesOut:
    """New recovery codes; the old ones stop working."""
    codes = await identity.new_recovery_codes(principal.user, password=data.password)
    await AuditService(db).record(
        "user.recovery_codes_replaced",
        "user",
        principal.user.id,
        actor_id=principal.user.id,
        journal_id=principal.journal.id,
    )
    await db.commit()
    return RecoveryCodesOut(codes=codes)


@router.post("/me/two-factor/disable", status_code=204)
async def disable_two_factor(
    data: PasswordIn,
    principal: Principal = Depends(get_principal),
    db: AsyncSession = Depends(get_db),
    identity: IdentityService = Depends(get_identity_service),
) -> None:
    """Turn two-factor sign-in off. Roles that need it stop working until it is on again."""
    if principal.user.totp_enabled_at is None:
        raise ValidationFailed("Two-factor sign-in is already off.", code="two_factor_disabled")
    await identity.disable_two_factor(principal.user, password=data.password)
    await identity.notify_two_factor_change(
        principal.user, journal_name=principal.journal.name, on=False, by=None
    )
    await AuditService(db).record(
        "user.two_factor_disabled",
        "user",
        principal.user.id,
        actor_id=principal.user.id,
        journal_id=principal.journal.id,
    )
    await db.commit()
