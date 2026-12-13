"""Purpose: Sign backup commands that a site pulls from Central.
Author: Doug Hesseltine
Created: 2026-12-12
Modified: 2026-12-12
Version: 1.0.3

A queued command asks the site to pull. The poke carries no command.
The command is valid only when this server's key signed it.
"""

import base64
import json
import os
import re
import secrets
import threading
import time
import urllib.error
import urllib.request

from app.db import connect
from app.report import wake_target
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey
from cryptography.hazmat.primitives.serialization import Encoding, NoEncryption, PrivateFormat, PublicFormat

SCHEDULES = ("off", "2h", "4h", "8h", "12h", "daily", "weekly", "fortnightly", "monthly")
ACTIONS = ("backup", "schedule", "retention", "update")
JOB_ID = re.compile(r"^hfj-[a-f0-9]{20}$")


def canonical(payload):
    return json.dumps(payload, sort_keys=True, separators=(",", ":"))


def schedule_payload(schedule, hour, minute):
    if schedule not in SCHEDULES:
        return None
    if isinstance(hour, bool) or isinstance(minute, bool):
        return None
    if not isinstance(hour, int) or not isinstance(minute, int):
        return None
    if hour < 0 or hour > 23 or minute < 0 or minute > 59:
        return None
    return canonical({"hour": hour, "minute": minute, "schedule": schedule})


def retention_payload(local, remote):
    left = four_counts(local)
    right = four_counts(remote)
    if left is None or right is None:
        return None
    return canonical({"local": left, "remote": right})


def four_counts(values):
    if not isinstance(values, list) or len(values) != 4:
        return None
    out = []
    for value in values:
        if isinstance(value, bool) or not isinstance(value, int) or value < 0 or value > 3650:
            return None
        out.append(value)
    return out


def job_message(site_id, job_id, action, exp, payload):
    return ("VAULTWARP-JOB\n%s\n%s\n%s\n%s\n%s\n" % (site_id, job_id, action, int(exp), payload)).encode("utf-8")


def signing_key(data_dir):
    path = os.path.join(data_dir, "job-signing.key")
    if os.path.exists(path):
        with open(path, "rb") as handle:
            raw = handle.read()
        if len(raw) != 32:
            raise OSError("signing key")
        return Ed25519PrivateKey.from_private_bytes(raw)
    key = Ed25519PrivateKey.generate()
    raw = key.private_bytes(Encoding.Raw, PrivateFormat.Raw, NoEncryption())
    flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL
    fd = os.open(path, flags, 0o600)
    try:
        os.write(fd, raw)
    finally:
        os.close(fd)
    return key


def public_b64(data_dir):
    raw = signing_key(data_dir).public_key().public_bytes(Encoding.Raw, PublicFormat.Raw)
    return base64.b64encode(raw).decode("ascii")


def sign_job(data_dir, site_id, job_id, action, exp, payload):
    signature = signing_key(data_dir).sign(job_message(site_id, job_id, action, exp, payload))
    return base64.b64encode(signature).decode("ascii")


def insert_command(conn, user_id, site_id, action, payload):
    if action not in ACTIONS or not isinstance(payload, str) or len(payload) > 400:
        return "rejected"
    existing = conn.execute(
        """
        SELECT id FROM commands
        WHERE site_id = %s AND finished_at IS NULL AND exp >= extract(epoch FROM now())::bigint
        """,
        (site_id,),
    ).fetchone()
    if existing is not None:
        return "waiting"
    job_id = "hfj-" + secrets.token_hex(10)
    exp = int(time.time()) + 30 * 60
    conn.execute(
        """
        INSERT INTO commands (id, site_id, user_id, action, payload, exp)
        VALUES (%s, %s, %s, %s, %s, %s)
        """,
        (job_id, site_id, user_id, action, payload, exp),
    )
    return "queued"


def pending_job(conn, site_id, data_dir):
    conn.execute(
        """
        UPDATE commands
        SET finished_at = now(), ok = FALSE, detail = 'expired'
        WHERE site_id = %s AND finished_at IS NULL AND exp < extract(epoch FROM now())::bigint
        """,
        (site_id,),
    )
    row = conn.execute(
        """
        SELECT id, action, payload, exp FROM commands
        WHERE site_id = %s AND finished_at IS NULL
        ORDER BY created_at
        LIMIT 1
        """,
        (site_id,),
    ).fetchone()
    if row is None:
        return None
    return {
        "id": row["id"],
        "action": row["action"],
        "exp": int(row["exp"]),
        "payload": row["payload"],
        "sig": sign_job(data_dir, str(site_id), row["id"], row["action"], int(row["exp"]), row["payload"]),
    }


def finish_command(conn, site_id, job_id, ok, error):
    if JOB_ID.fullmatch(job_id) is None:
        return False
    row = conn.execute(
        "SELECT finished_at FROM commands WHERE id = %s AND site_id = %s",
        (job_id, site_id),
    ).fetchone()
    if row is None:
        return False
    if row["finished_at"] is not None:
        return True
    conn.execute(
        """
        UPDATE commands
        SET finished_at = now(), ok = %s, detail = %s
        WHERE id = %s AND site_id = %s AND finished_at IS NULL
        """,
        (ok, error[:80], job_id, site_id),
    )
    return True


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def poke_later(site_id):
    threading.Thread(target=_poke_thread, args=(str(site_id),), daemon=True).start()


def _poke_thread(site_id):
    conn = connect()
    try:
        poke_site(conn, site_id)
    finally:
        conn.close()


def poke_site(conn, site_id, timeout=8):
    row = conn.execute(
        "SELECT address, wake_url, wake_token, revoked_at FROM sites WHERE id = %s",
        (site_id,),
    ).fetchone()
    if row is None or row["revoked_at"] is not None:
        return "missing"
    url = wake_target(row["address"], row["wake_url"])
    token = row["wake_token"] or ""
    if url == "" or len(token) != 48:
        return "missing"
    opener = urllib.request.build_opener(_NoRedirect)
    request = urllib.request.Request(
        url,
        data=b"{}",
        method="POST",
        headers={
            "Content-Type": "application/json",
            "User-Agent": "VaultWarpCentral",
            "X-Vault-Warp-Wake": token,
        },
    )
    try:
        with opener.open(request, timeout=timeout) as response:
            response.read(64)
            if response.status != 200:
                return "fail"
    except (urllib.error.URLError, TimeoutError, OSError):
        return "fail"
    return "ok"
