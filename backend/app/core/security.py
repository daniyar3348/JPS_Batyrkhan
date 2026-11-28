"""Password hashing (Argon2id), opaque tokens, and secrets sealed for storage."""

from __future__ import annotations

import asyncio
import base64
import hashlib
import hmac
import secrets
import threading
from collections.abc import Callable
from functools import cache
from typing import Any

from argon2 import PasswordHasher
from argon2.exceptions import InvalidHashError, VerificationError, VerifyMismatchError
from cryptography.fernet import Fernet, InvalidToken
from cryptography.hazmat.primitives import hashes
from cryptography.hazmat.primitives.kdf.hkdf import HKDF

_hasher = PasswordHasher()


def configure_password_hashing(*, time_cost: int, memory_kib: int, parallelism: int) -> None:
    global _hasher
    _hasher = PasswordHasher(time_cost=time_cost, memory_cost=memory_kib, parallelism=parallelism)
    _dummy_hash.cache_clear()


def hash_password(password: str) -> str:
    return _hasher.hash(password)


def verify_password(password_hash: str | None, password: str) -> bool:
    """Check a password. With no stored hash, still spends the same time so callers do not leak which accounts exist."""
    try:
        return _hasher.verify(password_hash or _dummy_hash(), password) and password_hash is not None
    except (VerifyMismatchError, VerificationError, InvalidHashError):
        return False


# Each Argon2 computation takes 64 MiB and about a tenth of a second of CPU. A burst of sign-ins (or an
# attack on the sign-in form) waits here instead of exhausting the memory limit of the API container.
_HASHING_SLOTS = threading.BoundedSemaphore(2)


def _limited[T](work: Callable[..., T], *args: Any) -> T:
    with _HASHING_SLOTS:
        return work(*args)


async def hash_password_async(password: str) -> str:
    """Argon2 takes CPU on purpose: off the event loop, so other requests go on."""
    return await asyncio.to_thread(_limited, hash_password, password)


async def verify_password_async(password_hash: str | None, password: str) -> bool:
    return await asyncio.to_thread(_limited, verify_password, password_hash, password)


def password_needs_rehash(password_hash: str) -> bool:
    return _hasher.check_needs_rehash(password_hash)


@cache
def _dummy_hash() -> str:
    return _hasher.hash(secrets.token_urlsafe(16))


def _box(key: str) -> Fernet:
    derived = HKDF(algorithm=hashes.SHA256(), length=32, salt=None, info=b"jps sealed secrets").derive(
        key.encode()
    )
    return Fernet(base64.urlsafe_b64encode(derived))


def seal(value: str, *, key: str) -> str:
    """Encrypt a secret kept in the database (authenticator keys) with a key derived from JPS_SECRET_KEY,
    so a copy of the database alone does not reveal it."""
    return _box(key).encrypt(value.encode()).decode()


def unseal(value: str, *, key: str) -> str | None:
    """None when the value was sealed with another key (JPS_SECRET_KEY changed)."""
    try:
        return _box(key).decrypt(value.encode()).decode()
    except InvalidToken:
        return None


def new_token(nbytes: int = 32) -> str:
    return secrets.token_urlsafe(nbytes)


def hash_token(token: str) -> str:
    """Tokens are stored hashed, so a database leak does not expose live sessions or reset links."""
    return hashlib.sha256(token.encode()).hexdigest()


def tokens_equal(a: str, b: str) -> bool:
    return hmac.compare_digest(a.encode(), b.encode())
