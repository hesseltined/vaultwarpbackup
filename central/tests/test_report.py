"""Purpose: Check the Central report allowlist without a database.
Author: Doug Hesseltine
Created: 2026-12-11
Modified: 2026-12-11
Version: 1.0.0
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from app.report import report

BASE = {
    "address": "https://example.com",
    "at": "2026-12-11T23:00:00+00:00",
    "backup_at": "2026-12-11T22:00:00+00:00",
    "bytes": 1200,
    "destinations": ["local", "s3"],
    "error": "",
    "ok": True,
    "overdue": False,
    "php": "8.2.11",
    "plugin": "1.4.13",
    "schedule": "daily",
    "wordpress": "6.7.1",
}


def check(name, cond):
    if not cond:
        raise SystemExit(name)


clean = report(dict(BASE))
check("keeps the fixed fields", clean is not None and clean["address"] == "https://example.com")
extra = dict(BASE)
extra["passphrase"] = "secret"
check("rejects an extra field", report(extra) is None)
missing = dict(BASE)
del missing["bytes"]
check("rejects a missing field", report(missing) is None)
private = dict(BASE)
private["address"] = "https://10.1.1.1"
check("rejects an address that is an IP", report(private) is None)
off = dict(BASE)
off["schedule"] = "off"
off["overdue"] = True
check("rejects overdue when the schedule is off", report(off) is None)
none = dict(BASE)
none["ok"] = False
none["error"] = "none"
none["backup_at"] = ""
none["bytes"] = 0
none["destinations"] = []
check("allows a site with no backup yet", report(none) is not None)
print("all passed")
