"""Purpose: Time-based authenticator codes for Central sign-in.
Author: Doug Hesseltine
Created: 2026-12-11
Modified: 2026-12-11
Version: 1.0.0

RFC 6238 with HMAC-SHA1, a 30 second step, and 6 digits.
A failed check is false. It is never treated as a key.
"""

import base64
import hashlib
import hmac
import secrets
import struct
import time


def new_secret():
    return base64.b32encode(secrets.token_bytes(20)).decode("ascii").rstrip("=")


def code_at(secret, when):
    key = base64.b32decode(secret.upper() + "=" * ((8 - len(secret) % 8) % 8), casefold=True)
    counter = int(when) // 30
    digest = hmac.new(key, struct.pack(">Q", counter), hashlib.sha1).digest()
    offset = digest[-1] & 0x0F
    number = struct.unpack(">I", digest[offset:offset + 4])[0] & 0x7FFFFFFF
    return "%06d" % (number % 1000000)


def matches(secret, code, now=None):
    if not isinstance(code, str) or len(code) != 6 or not code.isdigit():
        return False
    if not isinstance(secret, str) or secret == "":
        return False
    moment = time.time() if now is None else now
    for shift in (-30, 0, 30):
        if hmac.compare_digest(code_at(secret, moment + shift), code):
            return True
    return False
