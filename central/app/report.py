"""Purpose: Accept only the fixed Central report fields.
Author: Doug Hesseltine
Created: 2026-12-11
Modified: 2026-12-11
Version: 1.0.0

The same rules live in includes/lib.php. Extra keys are rejected.
"""

import re
from urllib.parse import urlparse

FIELDS = (
    "address",
    "at",
    "backup_at",
    "bytes",
    "destinations",
    "error",
    "ok",
    "overdue",
    "php",
    "plugin",
    "schedule",
    "wordpress",
)

DESTINATIONS = ("local", "ftp", "sftp", "s3", "gdrive", "dropbox")
SCHEDULES = ("off", "2h", "4h", "8h", "12h", "daily", "weekly", "fortnightly", "monthly")
STAMP = re.compile(r"^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$")
PLUGIN = re.compile(r"^\d{1,3}\.\d{1,3}\.\d{1,4}$")
RUNTIME = re.compile(r"^\d{1,2}\.\d{1,3}(\.\d{1,4})?$")
MAX_BYTES = 1099511627776


def address(value):
    if not isinstance(value, str) or not 12 <= len(value) <= 200:
        return ""
    parts = urlparse(value)
    if parts.scheme != "https" or not parts.hostname:
        return ""
    if parts.username or parts.password or parts.query or parts.fragment or parts.port:
        return ""
    host = parts.hostname.lower()
    if re.fullmatch(r"\d{1,3}(\.\d{1,3}){3}", host) or ":" in host:
        return ""
    if not re.fullmatch(r"[a-z0-9.-]+", host) or ".." in host:
        return ""
    path = parts.path or ""
    if path and not re.fullmatch(r"/[A-Za-z0-9._~/-]*", path):
        return ""
    return "https://" + host + path


def report(fields):
    """Return a cleaned report, or None when the body is not the fixed list."""
    if not isinstance(fields, dict) or tuple(sorted(fields)) != FIELDS:
        return None
    site = address(fields["address"])
    at = fields["at"] if isinstance(fields["at"], str) else ""
    backup_at = fields["backup_at"] if isinstance(fields["backup_at"], str) else ""
    if not site or not STAMP.fullmatch(at):
        return None
    if backup_at and not STAMP.fullmatch(backup_at):
        return None
    if not isinstance(fields["ok"], bool) or not isinstance(fields["overdue"], bool):
        return None
    error = fields["error"] if isinstance(fields["error"], str) else None
    if fields["ok"]:
        if error != "" or not backup_at:
            return None
    elif error == "none":
        if backup_at:
            return None
    elif error != "failed" or not backup_at:
        return None
    if fields["schedule"] not in SCHEDULES:
        return None
    if fields["schedule"] == "off" and fields["overdue"]:
        return None
    if isinstance(fields["bytes"], bool) or not isinstance(fields["bytes"], int):
        return None
    if fields["bytes"] < 0 or fields["bytes"] > MAX_BYTES:
        return None
    raw_dest = fields["destinations"]
    if not isinstance(raw_dest, list) or len(raw_dest) > 6:
        return None
    destinations = []
    for item in raw_dest:
        if item not in DESTINATIONS or item in destinations:
            return None
        destinations.append(item)
    plugin = fields["plugin"] if isinstance(fields["plugin"], str) else ""
    wordpress = fields["wordpress"] if isinstance(fields["wordpress"], str) else ""
    php = fields["php"] if isinstance(fields["php"], str) else ""
    if not PLUGIN.fullmatch(plugin) or not RUNTIME.fullmatch(wordpress) or not RUNTIME.fullmatch(php):
        return None
    return {
        "address": site,
        "at": at,
        "backup_at": backup_at,
        "bytes": fields["bytes"],
        "destinations": destinations,
        "error": error,
        "ok": fields["ok"],
        "overdue": fields["overdue"],
        "php": php,
        "plugin": plugin,
        "schedule": fields["schedule"],
        "wordpress": wordpress,
    }
