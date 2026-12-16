"""Password hashing and session tokens, using only the standard library.

Passwords: scrypt (memory-hard, in hashlib) with a random salt. The parameters are
stored in the hash string, so the cost can be raised later without breaking old hashes.
Tokens: 256 random bits, given to the client once; only their SHA-256 is stored.
"""

import base64
import hashlib
import hmac
import secrets

_R, _P, _DKLEN = 8, 1, 32


def _b64(b: bytes) -> str:
    return base64.b64encode(b).decode()


def hash_password(password: str, cost: int = 2**15) -> str:
    salt = secrets.token_bytes(16)
    dk = hashlib.scrypt(
        password.encode(), salt=salt, n=cost, r=_R, p=_P, dklen=_DKLEN, maxmem=128 * cost * _R * 2
    )
    return f"scrypt${cost}${_R}${_P}${_b64(salt)}${_b64(dk)}"


def verify_password(password: str, stored: str) -> bool:
    try:
        algo, n, r, p, salt, expected = stored.split("$")
        if algo != "scrypt":
            return False
        n_, r_, p_ = int(n), int(r), int(p)
        dk = hashlib.scrypt(
            password.encode(),
            salt=base64.b64decode(salt),
            n=n_,
            r=r_,
            p=p_,
            dklen=len(base64.b64decode(expected)),
            maxmem=128 * n_ * r_ * 2,
        )
    except (ValueError, TypeError):
        return False
    return hmac.compare_digest(dk, base64.b64decode(expected))


# Verified against when the email is unknown, so a wrong email and a wrong password take
# the same time and an attacker cannot use response time to discover valid accounts.
_DUMMY_HASH = hash_password(secrets.token_urlsafe(16), cost=2**15)


def burn_time_like_a_real_check(password: str) -> None:
    verify_password(password, _DUMMY_HASH)


def new_token() -> str:
    return secrets.token_urlsafe(32)


def token_digest(token: str) -> str:
    return hashlib.sha256(token.encode()).hexdigest()
