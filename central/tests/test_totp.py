"""Purpose: Check authenticator codes against the published test vector.
Author: Doug Hesseltine
Created: 2026-12-11
Modified: 2026-12-11
Version: 1.0.0
"""

import base64
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from app.totp import code_at, matches

secret = base64.b32encode(b"12345678901234567890").decode("ascii").rstrip("=")
if code_at(secret, 59) != "287082":
    raise SystemExit("vector")
if not matches(secret, "287082", now=59):
    raise SystemExit("match")
if matches(secret, "000000", now=59):
    raise SystemExit("reject")
if matches("", "287082", now=59):
    raise SystemExit("empty secret")
print("all passed")
