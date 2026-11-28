from __future__ import annotations

from collections.abc import Awaitable, Callable
from dataclasses import dataclass

from fastapi import Depends
from sqlalchemy.ext.asyncio import AsyncSession

from app.core.config import Settings
from app.core.deps import get_db, get_settings
from app.core.errors import Forbidden
from app.modules.identity.deps import CurrentAuth, get_current_auth
from app.modules.identity.models import AuthSession, User
from app.modules.journals.models import Journal
from app.modules.journals.permissions import Capability, Role, capabilities_for
from app.modules.journals.service import JournalService


@dataclass(frozen=True)
class Principal:
    """The signed-in user together with the roles they can use in the current journal."""

    user: User
    session: AuthSession
    journal: Journal
    roles: frozenset[Role]
    capabilities: frozenset[Capability]
    # Held, but withheld until the user turns on two-factor sign-in.
    roles_awaiting_two_factor: frozenset[Role] = frozenset()

    def can(self, capability: Capability) -> bool:
        return capability in self.capabilities


def get_journal_service(
    db: AsyncSession = Depends(get_db), settings: Settings = Depends(get_settings)
) -> JournalService:
    return JournalService(db, settings)


async def get_current_journal(service: JournalService = Depends(get_journal_service)) -> Journal:
    return await service.get_current()


def usable_roles(
    user: User, roles: frozenset[Role], settings: Settings
) -> tuple[frozenset[Role], frozenset[Role]]:
    """The roles the user can act in now, and those that wait for two-factor sign-in to be turned on."""
    if user.totp_enabled_at is not None:
        return roles, frozenset()
    waiting = frozenset(r for r in roles if r in settings.two_factor_required_roles)
    return roles - waiting, waiting


async def get_principal(
    auth: CurrentAuth = Depends(get_current_auth),
    journal: Journal = Depends(get_current_journal),
    service: JournalService = Depends(get_journal_service),
    settings: Settings = Depends(get_settings),
) -> Principal:
    roles, waiting = usable_roles(auth.user, await service.roles_of(journal.id, auth.user.id), settings)
    return Principal(
        user=auth.user,
        session=auth.session,
        journal=journal,
        roles=roles,
        capabilities=capabilities_for(roles),
        roles_awaiting_two_factor=waiting,
    )


def require(*capabilities: Capability) -> Callable[..., Awaitable[Principal]]:
    async def dependency(principal: Principal = Depends(get_principal)) -> Principal:
        if not all(principal.can(capability) for capability in capabilities):
            raise Forbidden()
        return principal

    return dependency
