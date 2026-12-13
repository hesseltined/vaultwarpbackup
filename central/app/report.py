"""Purpose: Accept only the fixed Central report fields.
Author: Doug Hesseltine
Created: 2026-12-11
Modified: 2026-12-12
Version: 1.2.2

The same rules live in includes/lib.php. Extra keys are rejected.
"""

import re
from urllib.parse import urlparse

FIELDS = (
    "address",
    "at",
    "backup_at",
    "bytes",
    "clock",
    "destinations",
    "error",
    "keep",
    "ok",
    "overdue",
    "php",
    "plugin",
    "poke",
    "schedule",
    "wake",
    "wordpress",
)
FIELDS_WITHOUT_WAKE = tuple(key for key in FIELDS if key not in ("poke", "wake"))

DESTINATIONS = ("local", "ftp", "sftp", "s3", "gdrive", "dropbox")
SCHEDULES = ("off", "2h", "4h", "8h", "12h", "daily", "weekly", "fortnightly", "monthly")
BACKUP_KEYS = ("at", "bytes", "destinations", "encrypted", "id", "incremental", "note", "pinned", "where")
WHERE = ("local", "remote", "both")
BACKUP_ID = re.compile(r"^hf-[A-Za-z0-9-]{8,80}$")
NOTE = re.compile(r"^[\x20-\x7e]{0,80}$")
STAMP = re.compile(r"^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$")
PLUGIN = re.compile(r"^\d{1,3}\.\d{1,3}\.\d{1,4}$")
POKE = re.compile(r"^[a-f0-9]{48}$")
CLOCK = re.compile(r"^([01]\d|2[0-3]):[0-5]\d$")
KEEP = re.compile(r"^\d{1,4}(,\d{1,4}){7}$")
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


def admin_url(value):
    """WordPress admin for a stored site address."""
    site = address(value)
    if site == "":
        return ""
    return site.rstrip("/") + "/wp-admin/"


def wake_target(site, value):
    """Return the wake URL when it is this site's Vault Warp route."""
    site_parts = urlparse(site)
    parts = urlparse(value if isinstance(value, str) else "")
    if parts.scheme != "https" or not parts.hostname or not site_parts.hostname:
        return ""
    if parts.username or parts.password or parts.fragment or parts.port:
        return ""
    if parts.hostname.lower() != site_parts.hostname.lower():
        return ""
    base = (site_parts.path or "").rstrip("/")
    pretty = base + "/wp-json/vault-warp/v1/wake"
    indexed = base + "/index.php/wp-json/vault-warp/v1/wake"
    host = parts.hostname.lower()
    if parts.query == "" and parts.path in (pretty, indexed):
        return "https://" + host + parts.path
    plain = base + "/" if base else "/"
    if parts.path in (plain, base + "/index.php") and parts.query == "rest_route=/vault-warp/v1/wake":
        return "https://" + host + parts.path + "?" + parts.query
    return ""


def report(fields):
    """Return a cleaned report, or None when the body is not the fixed list."""
    if not isinstance(fields, dict):
        return None
    keys = tuple(sorted(fields))
    if keys == FIELDS_WITHOUT_WAKE:
        fields = dict(fields)
        fields["poke"] = ""
        fields["wake"] = ""
    elif keys != FIELDS:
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
    clock = fields["clock"] if isinstance(fields["clock"], str) else ""
    keep = fields["keep"] if isinstance(fields["keep"], str) else ""
    if CLOCK.fullmatch(clock) is None or KEEP.fullmatch(keep) is None:
        return None
    if any(int(part) > 3650 for part in keep.split(",")):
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
    poke = fields["poke"] if isinstance(fields["poke"], str) else None
    wake = fields["wake"] if isinstance(fields["wake"], str) else None
    if poke is None or wake is None:
        return None
    if poke == "" and wake == "":
        checked = ""
    else:
        checked = wake_target(site, wake)
        if checked == "" or POKE.fullmatch(poke) is None:
            return None
    return {
        "address": site,
        "at": at,
        "backup_at": backup_at,
        "bytes": fields["bytes"],
        "clock": clock,
        "destinations": destinations,
        "keep": keep,
        "error": error,
        "ok": fields["ok"],
        "overdue": fields["overdue"],
        "php": php,
        "plugin": plugin,
        "poke": poke,
        "schedule": fields["schedule"],
        "wake": checked,
        "wordpress": wordpress,
    }


def catalog(body):
    """Return the cleaned backup list, or None when the body is not that list."""
    if not isinstance(body, dict) or set(body) != {"backups"}:
        return None
    rows = body["backups"]
    if not isinstance(rows, list) or len(rows) > 24:
        return None
    cleaned = []
    for row in rows:
        one = backup(row)
        if one is None:
            return None
        cleaned.append(one)
    return cleaned


def backup(row):
    if not isinstance(row, dict) or tuple(sorted(row)) != BACKUP_KEYS:
        return None
    stamp = row["at"] if isinstance(row["at"], str) else ""
    if not STAMP.fullmatch(stamp) or not isinstance(row["id"], str) or BACKUP_ID.fullmatch(row["id"]) is None:
        return None
    if isinstance(row["bytes"], bool) or not isinstance(row["bytes"], int):
        return None
    if row["bytes"] < 0 or row["bytes"] > MAX_BYTES:
        return None
    raw_dest = row["destinations"]
    if not isinstance(raw_dest, list) or len(raw_dest) > 6:
        return None
    destinations = []
    for item in raw_dest:
        if item not in DESTINATIONS or item in destinations:
            return None
        destinations.append(item)
    if not isinstance(row["encrypted"], bool) or not isinstance(row["incremental"], bool) or not isinstance(row["pinned"], bool):
        return None
    if row["where"] not in WHERE:
        return None
    note = row["note"] if isinstance(row["note"], str) else None
    if note is None or NOTE.fullmatch(note) is None:
        return None
    return {
        "at": stamp,
        "bytes": row["bytes"],
        "destinations": destinations,
        "encrypted": row["encrypted"],
        "id": row["id"],
        "incremental": row["incremental"],
        "note": note,
        "pinned": row["pinned"],
        "where": row["where"],
    }
