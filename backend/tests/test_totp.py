"""RFC 6238 test vectors and the rules around them."""

from __future__ import annotations

import base64
from datetime import UTC, datetime

from app.core import totp

# RFC 6238, appendix B: the SHA-1 secret is the ASCII string "12345678901234567890".
RFC_SECRET = base64.b32encode(b"12345678901234567890").decode()


def test_rfc_6238_vectors():
    # The RFC lists eight-digit codes; six-digit codes are their last six digits.
    for unix_time, expected in ((59, "94287082"), (1111111109, "07081804"), (1234567890, "89005924")):
        step = unix_time // 30
        assert totp.code_at(RFC_SECRET, step) == expected[-6:]


def test_verify_accepts_neighbouring_periods_once():
    secret = totp.new_secret()
    now = datetime(2026, 12, 1, 10, 0, 15, tzinfo=UTC)
    step = totp.step_of(now)
    assert totp.verify(secret, totp.code_at(secret, step), now, last_step=None) == step
    assert totp.verify(secret, totp.code_at(secret, step - 1), now, last_step=None) == step - 1
    assert totp.verify(secret, totp.code_at(secret, step - 2), now, last_step=None) is None
    # A code already used (or an older one) is refused.
    assert totp.verify(secret, totp.code_at(secret, step), now, last_step=step) is None
    assert totp.verify(secret, "12 34 5", now, last_step=None) is None


def test_recovery_codes_and_uri():
    codes = totp.new_recovery_codes()
    assert len(set(codes)) == 10 and all(len(c) == 11 and c[5] == "-" for c in codes)
    assert totp.hash_recovery_code(codes[0].upper().replace("-", " ")) == totp.hash_recovery_code(codes[0])
    uri = totp.provisioning_uri("ABC", account="asel@example.org", issuer="Test Journal")
    assert uri.startswith("otpauth://totp/Test%20Journal%3Aasel%40example.org?secret=ABC&issuer=Test+Journal")
