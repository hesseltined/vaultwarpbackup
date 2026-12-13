"""Purpose: Dashboard and the signed report API.
Author: Doug Hesseltine
Created: 2026-12-11
Modified: 2026-12-12
Version: 1.4.10

A site connects from the Vault Warp Central tab. The account holder clicks Allow.
There is no enrollment code.
The dashboard never asks for a backup archive or a remote password.
"""

import base64
import hashlib
import hmac
import io
import json
import os
import re
import secrets
import uuid
from datetime import datetime, timedelta, timezone
from urllib.parse import quote

from argon2 import PasswordHasher
from argon2.exceptions import VerifyMismatchError
from cryptography.exceptions import InvalidSignature
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PublicKey

import segno
from flask import Flask, Response, current_app, g, redirect, request
from markupsafe import Markup, escape

from app.db import connect
from app.delivery import push_form, push_row, save_push, save_smtp, save_templates, send_test_mail, send_test_push
from app.delivery import smtp_configured, smtp_form, smtp_row, template_form, template_row
from app.digest import backup_line, deliver, needs_backup, report_markup, retention_sentences, schedule_sentence, start_mailer
from app.jobs import finish_command, insert_command, pending_job, poke_later, poke_site, public_b64
from app.jobs import retention_payload, schedule_payload
from app.report import address as clean_address
from app.report import admin_url
from app.report import catalog as clean_catalog
from app.report import report as clean_report
from app.totp import matches as totp_matches
from app.totp import new_secret as new_totp_secret

HASHER = PasswordHasher()
EMAIL = re.compile(r"^[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}$")
BODY_CAP = 4096
CATALOG_CAP = 16384
SKEW = timedelta(minutes=5)

PAGE = """<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>@@TITLE@@</title>
<style>
:root { --vault:#003575; --deep:#012e65; --ink:#02142c; --cyan:#029ae5; --warp:#01bf69; --paper:#f3faf6; --line:#c5ddd4; --mist:#5d7380; }
* { box-sizing: border-box; }
body { margin: 0; font: 16px/1.45 "Segoe UI", system-ui, sans-serif; color: var(--ink); }
a { color: var(--vault); }
h1 { font-size: 1.5rem; margin: 0 0 16px; color: var(--vault); }
label { display: block; margin: 12px 0 4px; font-weight: 650; color: var(--vault); }
input, select, textarea { font: inherit; padding: 10px 12px; border: 1px solid var(--line); border-radius: 6px; background: var(--paper); }
input[type="checkbox"], input[type="radio"] { width: auto; padding: 0; }
.providers { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 8px; margin: 8px 0; }
.provider { display: flex; gap: 8px; align-items: center; border: 1px solid var(--line); border-radius: 8px; padding: 10px 12px; background: #fff; font-weight: 650; }
.provider.on { border-color: var(--warp); background: #e7f6ee; box-shadow: inset 0 0 0 1px var(--warp); }
textarea.template { width: 100%; min-height: 220px; font-family: ui-monospace, monospace; font-size: 12px; }
.manage { padding: 4px 18px 18px; }
.manage h3 { margin: 14px 0 4px; font-size: 1rem; color: var(--vault); }
.manage .row { display: flex; gap: 10px; flex-wrap: wrap; align-items: end; }
body.app .site-card input.code { width: 11rem; }
body.app .site-card input.num { width: 5.5rem; }
.oknote { color: #0a7a3e; }
button, .button { font: 700 15px/1.2 "Segoe UI", system-ui, sans-serif; background: var(--warp); color: var(--ink); border: 0; border-radius: 6px; padding: 10px 14px; text-decoration: none; display: inline-block; cursor: pointer; }
table { width: 100%; border-collapse: collapse; background: #fff; border: 1px solid var(--line); border-top: 4px solid var(--warp); }
th, td { text-align: left; padding: 10px 12px; border-bottom: 1px solid var(--line); vertical-align: top; }
code { font-family: ui-monospace, monospace; }
.late { color: #8a5a00; }
.bad { color: #8a3b2c; }
.ok { color: #0aad54; }
img.qr { display: block; width: 280px; height: auto; background: #fff; image-rendering: pixelated; }
body.app { background: var(--paper); }
body.app header { display: flex; justify-content: space-between; align-items: center; gap: 16px; padding: 14px 22px; background: var(--deep); }
body.app header a.home { color: #fff; text-decoration: none; font-weight: 750; font-size: 1.15rem; }
body.app header .warp { color: var(--warp); }
body.app header nav { display: flex; align-items: center; gap: 16px; }
body.app header nav a { color: #fff; text-decoration: none; font-weight: 650; }
body.app header nav a.on { box-shadow: inset 0 -2px 0 var(--warp); }
body.app header form { display: inline; background: transparent; border: 0; padding: 0; margin: 0; }
body.app header button { background: transparent; color: var(--paper); border: 1px solid rgba(243,250,246,.45); }
body.app main { width: min(1180px, calc(100% - 32px)); margin: 28px auto 48px; }
.workspace { display: grid; grid-template-columns: 300px minmax(0, 1fr); gap: 16px; align-items: start; }
.site-list { background: #fff; border: 1px solid var(--line); border-top: 4px solid var(--warp); border-radius: 10px; overflow: visible; }
.site-list a { display: flex; justify-content: space-between; gap: 8px; align-items: center; padding: 10px 12px; color: var(--ink); text-decoration: none; border-bottom: 1px solid var(--line); }
.site-list a.is-current { background: #e7f6ee; box-shadow: inset 3px 0 0 var(--warp); }
.site-list a:hover { position: relative; z-index: 2; }
.site-list .name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-weight: 650; }
.pager { display: flex; justify-content: space-between; align-items: center; gap: 8px; padding: 8px 12px; color: var(--mist); font-size: .88rem; }
.pager a { font-weight: 700; }
@media (max-width: 800px) { .workspace { grid-template-columns: 1fr; } }
.site-card { background: #fff; border: 1px solid var(--line); border-top: 4px solid var(--warp); border-radius: 10px; }
.site-head { display: flex; justify-content: space-between; gap: 16px; align-items: flex-start; padding: 16px 18px 6px; }
.site-head h2 { margin: 0 0 4px; font-size: 1.2rem; color: var(--deep); }
.meta { margin: 0 0 10px; color: var(--mist); font-size: .92rem; }
.stats { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; margin: 0 0 16px; }
.stat { background: #fff; border: 1px solid var(--line); border-top: 4px solid var(--vault); border-radius: 10px; padding: 12px 14px; }
.stat b { display: block; font-size: 1.7rem; line-height: 1.1; color: var(--deep); }
.stat span { color: var(--mist); font-size: .9rem; }
.stat.attn { border-top-color: #e09a3e; background: #fff6ec; }
.stat.ok { border-top-color: var(--warp); }
table.summary .addr { display: block; color: var(--mist); font-size: .82rem; font-weight: 500; }
a.admin { display: inline-block; margin: 0 0 12px; padding: 10px 16px; border: 1px solid var(--vault); border-radius: 6px; background: #fff; color: var(--vault); font-weight: 700; font-size: 15px; text-decoration: none; }
a.admin:hover { background: #e7f3fb; }
a.admin-inline { font-weight: 700; white-space: nowrap; }
.site-side a.revoke { display: inline-block; padding: 6px 10px; border: 1px solid var(--line); border-radius: 6px; color: var(--vault); font-weight: 700; text-decoration: none; }
table.summary tr.attn td { background: #fff6ec; }
table.summary td { white-space: nowrap; }
body.app table.summary form { background: transparent; border: 0; padding: 0; margin: 0; }
body.app table.summary button { padding: 6px 10px; }
table.summary td.keep, table.summary td.when { white-space: normal; }
@media (max-width: 800px) { .stats { grid-template-columns: 1fr; } }
body.app form.add-form, body.app form.update-all { width: fit-content; max-width: 100%; }
body.app form.update-all input.code { width: 16rem; }
.add-line { display: flex; gap: 8px; align-items: center; }
body.app .add-line input { flex: 0 0 auto; width: 36ch; max-width: calc(100vw - 160px); }
body.app .add-line button { width: auto; }
.site-side { display: flex; flex-direction: column; align-items: flex-end; gap: 8px; }
.pill { position: relative; white-space: nowrap; cursor: help; font-size: .78rem; font-weight: 750; letter-spacing: .02em; text-transform: uppercase; border-radius: 99px; padding: 4px 10px; background: #e7f6ee; color: #0a7a3e; }
.pill.bad { background: #f8ebe7; color: #8a3b2c; }
.pill.late { background: #f8f1e4; color: #8a5a00; }
.pill.quiet { background: #e7eef5; color: var(--vault); }
.pill .tip { display: none; position: absolute; z-index: 8; right: 0; top: calc(100% + 8px); width: 220px; padding: 8px 10px; background: var(--deep); color: #fff; border-radius: 8px; font-size: .8rem; font-weight: 500; letter-spacing: 0; text-transform: none; line-height: 1.35; white-space: normal; box-shadow: 0 8px 24px rgba(2,20,44,.18); }
.pill:hover .tip, .pill:focus-within .tip { display: block; }
body.app .site-card form { background: transparent; border: 0; padding: 0; margin: 0; }
body.app .site-card button { background: transparent; color: var(--vault); border: 1px solid var(--line); padding: 6px 10px; }
.backup-wrap { padding: 4px 18px 16px; }
.backup-wrap h3 { margin: 10px 0 4px; font-size: 1rem; color: var(--vault); }
table.backups { border-top: 0; margin-top: 8px; }
table.backups th { font-size: .78rem; text-transform: uppercase; letter-spacing: .04em; color: var(--mist); }
.chip { display: inline-block; margin: 0 4px 4px 0; padding: 2px 8px; border-radius: 99px; background: #e7f6ee; color: var(--deep); font-size: .78rem; font-weight: 650; }
.chip.flag { background: #e7f3fb; color: var(--vault); }
.note { color: var(--mist); }
body.app h1 { display: inline-block; border-bottom: 3px solid var(--warp); padding-bottom: 6px; }
body.app form { background: #fff; border: 1px solid var(--line); border-top: 4px solid var(--warp); padding: 16px 18px; margin: 0 0 16px; }
body.app input { width: min(420px, 100%); }
body.app input[type="checkbox"], body.app input[type="radio"] { width: auto; }
body.app input.topic, body.app input.emails { width: min(100%, 64ch); }
label.check { display: flex; align-items: center; gap: 8px; width: fit-content; max-width: 100%; }
body.gate { min-height: 100vh; display: grid; place-items: center; background: var(--deep); }
body.gate header { display: none; }
body.gate main { width: min(420px, calc(100% - 28px)); margin: 28px auto; background: #fff; border-top: 4px solid var(--warp); border-radius: 10px; padding: 28px 26px 18px; box-shadow: 0 18px 50px rgba(0,0,0,.35); }
body.gate .brand { text-align: center; margin: 0 0 4px; }
body.gate .brand img { width: 210px; height: auto; }
body.gate h1 { text-align: center; }
body.gate form { background: transparent; border: 0; padding: 0; margin: 0; }
body.gate input, body.gate button { width: 100%; }
body.gate .fine { color: var(--mist); font-size: .92rem; text-align: center; }
</style>
</head>
<body class="@@MODE@@">
<header><a class="home" href="/"><span>Vault</span><span class="warp">Warp</span> Central</a><nav>@@NAV@@</nav></header>
<main>@@BRAND@@<h1>@@TITLE@@</h1>@@BODY@@</main>
</body>
</html>
"""


def build():
    app = Flask(__name__)
    app.config["PUBLIC_BASE_URL"] = os.environ.get("PUBLIC_BASE_URL", "").rstrip("/")
    app.config["DATA_DIR"] = os.environ.get("DATA_DIR", "/data")
    app.config["TRUST_PROXY"] = os.environ.get("TRUST_PROXY", "") == "1"

    @app.before_request
    def open_db():
        g.db = connect()
        if request.path.startswith("/v1/") or request.path == "/healthz":
            return None
        g.user = current_user()
        return None

    @app.teardown_request
    def close_db(_exc):
        db = g.pop("db", None)
        if db is not None:
            db.close()

    @app.after_request
    def headers(resp):
        resp.headers["X-Content-Type-Options"] = "nosniff"
        resp.headers["Referrer-Policy"] = "no-referrer"
        resp.headers["Content-Security-Policy"] = "default-src 'self'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'"
        resp.headers["X-Frame-Options"] = "DENY"
        secure = app.config["PUBLIC_BASE_URL"].startswith("https://")
        token = getattr(g, "pending_cookie", "")
        if token:
            resp.set_cookie(
                "vwcentral",
                token,
                max_age=12 * 3600,
                httponly=True,
                secure=secure,
                samesite="Lax",
                path="/",
            )
        challenge = getattr(g, "challenge_cookie", "")
        if challenge:
            resp.set_cookie(
                "vwpending",
                challenge,
                max_age=600,
                httponly=True,
                secure=secure,
                samesite="Lax",
                path="/",
            )
            resp.delete_cookie("vwcentral", path="/")
        if getattr(g, "clear_challenge", False):
            resp.delete_cookie("vwpending", path="/")
        return resp

    @app.errorhandler(_Redirect)
    def handle_redirect(exc):
        return exc.response

    @app.get("/healthz")
    def healthz():
        return Response("ok\n", mimetype="text/plain")

    @app.post("/v1/enroll")
    def enroll():
        if not limit("enroll:" + client_ip(), 30, 10):
            return rejected(400)
        raw = request.get_data(cache=False, as_text=False)
        body = read_json(raw)
        if body is None or set(body) != {"code", "public_key", "address"}:
            return rejected(400)
        site_address = clean_address(body.get("address", ""))
        public = decode_key(body.get("public_key", ""))
        code = body.get("code", "")
        if not site_address or public is None or not isinstance(code, str) or len(code) < 20 or len(code) > 80:
            return rejected(400)
        code_hash = hashlib.sha256(code.encode("utf-8")).hexdigest()
        row = g.db.execute(
            """
            SELECT site_id, user_id FROM enrollments
            WHERE code_hash = %s AND used_at IS NULL AND expires_at > now()
            """,
            (code_hash,),
        ).fetchone()
        if row is None:
            g.db.rollback()
            return rejected(400)
        g.db.execute(
            """
            UPDATE sites
            SET public_key = %s, address = %s, revoked_at = NULL
            WHERE id = %s AND user_id = %s
            """,
            (public, site_address, row["site_id"], row["user_id"]),
        )
        g.db.execute("UPDATE enrollments SET used_at = now() WHERE code_hash = %s", (code_hash,))
        g.db.commit()
        return Response(
            json.dumps({"site_id": str(row["site_id"]), "canonical_url": app.config["PUBLIC_BASE_URL"]}),
            mimetype="application/json",
        )

    @app.post("/v1/pair")
    def pair_create():
        if not limit("pair:" + client_ip(), 10, 10):
            return rejected(400)
        raw = request.get_data(cache=False, as_text=False)
        body = read_json(raw)
        if body is None or set(body) != {"public_key", "address"}:
            return rejected(400)
        site_address = clean_address(body.get("address", ""))
        public = decode_key(body.get("public_key", ""))
        if not site_address or public is None:
            return rejected(400)
        claim = secrets.token_urlsafe(24)
        host = site_address.split("/")[2]
        g.db.execute(
            """
            INSERT INTO pairings (claim_hash, public_key, address, label, expires_at)
            VALUES (%s, %s, %s, %s, now() + interval '15 minutes')
            """,
            (hash_token(claim), public, site_address, host[:80]),
        )
        g.db.commit()
        return Response(
            json.dumps({"claim": claim, "canonical_url": app.config["PUBLIC_BASE_URL"]}),
            mimetype="application/json",
        )

    @app.get("/v1/pair/<claim>")
    def pair_status(claim):
        if not pair_claim(claim) or not limit("pair-read:" + client_ip(), 60, 10):
            return rejected(400)
        row = pairing_row(claim)
        if row is None:
            return Response(json.dumps({"status": "expired"}), mimetype="application/json")
        if row["site_id"]:
            owner = g.db.execute(
                """
                SELECT users.email FROM sites
                JOIN users ON users.id = sites.user_id
                WHERE sites.id = %s
                """,
                (row["site_id"],),
            ).fetchone()
            payload = {
                "status": "approved",
                "site_id": str(row["site_id"]),
                "account": owner["email"] if owner else "",
                "canonical_url": app.config["PUBLIC_BASE_URL"],
                "central_key": central_public(),
            }
        else:
            payload = {"status": "waiting"}
        return Response(json.dumps(payload), mimetype="application/json")

    @app.get("/pair/<claim>")
    def pair_form(claim):
        if not pair_claim(claim):
            return rejected(400)
        if not g.user:
            resp = redirect("/login")
            resp.set_cookie("vwnext", "/pair/" + claim, max_age=900, httponly=True, secure=app.config["PUBLIC_BASE_URL"].startswith("https://"), samesite="Lax", path="/")
            return resp
        row = pairing_row(claim)
        if row is None:
            return page("Connect a site", "<p>That connection expired. Go back to Vault Warp and choose Connect again.</p>", nav("Sites"))
        if row["site_id"]:
            return page("Connect a site", "<p>This site is connected. Return to the Central tab in Vault Warp.</p>", nav("Sites"))
        return page("Connect a site", pair_allow_html(claim, row, g.user["email"]), nav("Sites"))

    @app.post("/pair/<claim>")
    def pair_allow(claim):
        user = require_user()
        if not pair_claim(claim) or not csrf_ok():
            return rejected(400)
        if accept_claim(user, claim) is None:
            return redirect("/pair/" + claim)
        return redirect("/")

    @app.post("/v1/report")
    def ingest():
        raw = request.get_data(cache=False, as_text=False)
        if raw is None or len(raw) > BODY_CAP:
            return rejected(400)
        site_id = request.headers.get("X-Vault-Warp-Site", "")
        stamp = request.headers.get("X-Vault-Warp-Time", "")
        nonce = request.headers.get("X-Vault-Warp-Nonce", "")
        signature = request.headers.get("X-Vault-Warp-Signature", "")
        if not valid_stamp(stamp) or not re.fullmatch(r"[A-Za-z0-9]{32}", nonce):
            return rejected(401)
        try:
            site_uuid = uuid.UUID(site_id)
            sig = base64.b64decode(signature, validate=True)
        except (ValueError, TypeError):
            return rejected(401)
        if len(sig) != 64:
            return rejected(401)
        row = g.db.execute(
            "SELECT public_key, revoked_at FROM sites WHERE id = %s",
            (site_uuid,),
        ).fetchone()
        if row is None or row["revoked_at"] is not None or not row["public_key"]:
            return rejected(401)
        if not limit("report:" + str(site_uuid), 120, 60):
            return rejected(401)
        signed = signature_message("POST", "/v1/report", stamp, nonce, raw)
        if not verify(row["public_key"], sig, signed):
            return rejected(401)
        try:
            parsed = json.loads(raw.decode("utf-8"))
        except (UnicodeError, json.JSONDecodeError):
            return rejected(400)
        cleaned = clean_report(parsed)
        if cleaned is None:
            return rejected(400)
        poke = cleaned.pop("poke", "")
        wake = cleaned.pop("wake", "")
        inserted = g.db.execute(
            """
            INSERT INTO nonces (site_id, nonce) VALUES (%s, %s)
            ON CONFLICT DO NOTHING RETURNING nonce
            """,
            (site_uuid, nonce),
        ).fetchone()
        if inserted is None:
            g.db.rollback()
            return rejected(401)
        g.db.execute("DELETE FROM nonces WHERE seen_at < now() - interval '1 day'")
        if poke and wake:
            g.db.execute(
                """
                UPDATE sites
                SET last_report = %s::jsonb, last_report_at = now(), wake_url = %s, wake_token = %s
                WHERE id = %s AND revoked_at IS NULL
                """,
                (json.dumps(cleaned), wake, poke, site_uuid),
            )
        else:
            g.db.execute(
                """
                UPDATE sites
                SET last_report = %s::jsonb, last_report_at = now()
                WHERE id = %s AND revoked_at IS NULL
                """,
                (json.dumps(cleaned), site_uuid),
            )
        g.db.commit()
        body = {"ok": True, "canonical_url": app.config["PUBLIC_BASE_URL"], "central_key": central_public()}
        return Response(json.dumps(body), mimetype="application/json")

    @app.post("/v1/catalog")
    def ingest_catalog():
        raw = request.get_data(cache=False, as_text=False)
        if raw is None or len(raw) > CATALOG_CAP:
            return rejected(400)
        site_uuid = signed_site("POST", "/v1/catalog", raw, "catalog:")
        if site_uuid is None:
            return rejected(401)
        try:
            parsed = json.loads(raw.decode("utf-8"))
        except (UnicodeError, json.JSONDecodeError):
            return rejected(400)
        cleaned = clean_catalog(parsed)
        if cleaned is None:
            return rejected(400)
        if not remember_nonce(site_uuid):
            return rejected(401)
        g.db.execute(
            """
            UPDATE sites
            SET catalog = %s::jsonb, catalog_at = now()
            WHERE id = %s AND revoked_at IS NULL
            """,
            (json.dumps(cleaned), site_uuid),
        )
        g.db.commit()
        return Response(json.dumps({"ok": True}), mimetype="application/json")

    @app.post("/v1/jobs/pull")
    def pull_jobs():
        raw = request.get_data(cache=False, as_text=False)
        if raw != b"{}":
            return rejected(400)
        site_uuid = signed_site("POST", "/v1/jobs/pull", raw, "jobs:")
        if site_uuid is None or not remember_nonce(site_uuid):
            return rejected(401)
        job = pending_job(g.db, site_uuid, current_app.config["DATA_DIR"])
        g.db.commit()
        jobs = [job] if job else []
        return Response(json.dumps({"jobs": jobs}), mimetype="application/json")

    @app.post("/v1/jobs/result")
    def job_result():
        raw = request.get_data(cache=False, as_text=False)
        if raw is None or len(raw) > BODY_CAP:
            return rejected(400)
        site_uuid = signed_site("POST", "/v1/jobs/result", raw, "jobs:")
        if site_uuid is None:
            return rejected(401)
        try:
            parsed = json.loads(raw.decode("utf-8"))
        except (UnicodeError, json.JSONDecodeError):
            return rejected(400)
        if not isinstance(parsed, dict) or tuple(sorted(parsed)) != ("error", "id", "ok"):
            return rejected(400)
        job_id = parsed["id"] if isinstance(parsed["id"], str) else ""
        error = parsed["error"] if isinstance(parsed["error"], str) else None
        if not isinstance(parsed["ok"], bool) or error is None or len(error) > 80:
            return rejected(400)
        if parsed["ok"] and error != "":
            return rejected(400)
        if not re.fullmatch(r"[\x20-\x7e]*", error):
            return rejected(400)
        if not remember_nonce(site_uuid):
            return rejected(401)
        if not finish_command(g.db, site_uuid, job_id, parsed["ok"], error):
            g.db.rollback()
            return rejected(400)
        g.db.commit()
        return Response(json.dumps({"ok": True}), mimetype="application/json")

    @app.get("/login")
    def login_form():
        if g.user:
            return redirect("/")
        return page("Sign in", login_html(), "")

    @app.post("/login")
    def login_post():
        if not limit("login:" + client_ip(), 10, 10):
            return page("Sign in", "<p>Try again in a few minutes.</p>", "")
        email = clean_email(request.form.get("email", ""))
        password = request.form.get("password", "")
        row = None
        if email:
            row = g.db.execute(
                "SELECT id, password_hash, totp_secret, totp_confirmed FROM users WHERE email = %s",
                (email,),
            ).fetchone()
        if row is None or not check_password(row["password_hash"], password):
            return page("Sign in", "<p>That email or password did not match.</p>" + login_html(), "")
        return begin_second_factor(row)

    @app.post("/logout")
    def logout():
        require_user()
        if not csrf_ok():
            return rejected(400)
        token = request.cookies.get("vwcentral", "")
        if token:
            g.db.execute("DELETE FROM sessions WHERE token_hash = %s", (hash_token(token),))
            g.db.commit()
        resp = redirect("/login")
        resp.delete_cookie("vwcentral", path="/")
        resp.delete_cookie("vwpending", path="/")
        return resp

    @app.get("/2fa/setup.png")
    def setup_qr():
        pending = require_pending("setup")
        resp = Response(qr_png(otpauth_uri(pending["email"], pending["totp_secret"])), mimetype="image/png")
        resp.headers["Cache-Control"] = "no-store"
        return resp

    @app.get("/2fa/setup")
    def setup_form():
        pending = require_pending("setup")
        return page("Set up the authenticator", setup_html(pending), "")

    @app.post("/2fa/setup")
    def setup_post():
        pending = require_pending("setup")
        if not same_text(request.form.get("csrf", ""), pending["csrf"]):
            return rejected(400)
        if not limit("2fa:" + str(pending["id"]), 8, 10):
            return page("Set up the authenticator", "<p>Try again in a few minutes.</p>", "")
        if not totp_matches(pending["totp_secret"], request.form.get("code", "").strip()):
            return page("Set up the authenticator", "<p>That code did not match.</p>" + str(setup_html(pending)), "")
        g.db.execute("UPDATE users SET totp_confirmed = TRUE WHERE id = %s", (pending["id"],))
        g.db.execute("DELETE FROM recovery_codes WHERE user_id = %s", (pending["id"],))
        codes = []
        for _ in range(8):
            one = secrets.token_hex(5)
            codes.append(one)
            g.db.execute(
                "INSERT INTO recovery_codes (code_hash, user_id) VALUES (%s, %s)",
                (hash_token(one), pending["id"]),
            )
        g.db.execute("DELETE FROM pending_auth WHERE token_hash = %s", (g.pending_token_hash,))
        start_session(pending["id"])
        return page("Recovery codes", recovery_html(codes), "")

    @app.get("/2fa")
    def verify_form():
        pending = require_pending("verify")
        return page("Authenticator code", verify_html(pending), "")

    @app.post("/2fa")
    def verify_post():
        pending = require_pending("verify")
        if not same_text(request.form.get("csrf", ""), pending["csrf"]):
            return rejected(400)
        if not limit("2fa:" + str(pending["id"]), 8, 10):
            return page("Authenticator code", "<p>Try again in a few minutes.</p>", "")
        typed = request.form.get("code", "").strip().replace(" ", "")
        if not totp_matches(pending["totp_secret"], typed) and not use_recovery(pending["id"], typed):
            return page("Authenticator code", "<p>That code did not match.</p>" + str(verify_html(pending)), "")
        g.db.execute("DELETE FROM pending_auth WHERE token_hash = %s", (g.pending_token_hash,))
        start_session(pending["id"])
        return redirect("/")

    @app.get("/")
    def home():
        user = require_user()
        nxt = request.cookies.get("vwnext", "")
        if pair_path(nxt):
            resp = redirect(nxt)
            resp.delete_cookie("vwnext", path="/")
            return resp
        note = request.args.get("note", "")
        if request.args.get("site") or request.args.get("page") or (note and note not in ("checked", "nocheck", "nocontact", "updated", "code", "limited")):
            return redirect("/sites?" + request.query_string.decode())
        return page("Summary", summary_body(user, summary_notice() if note else ""), nav("Summary"))

    @app.get("/sites")
    def sites_page():
        user = require_user()
        return page("Sites", sites_body(user, flash_text()), nav("Sites"))

    @app.get("/sites/add")
    def add_site_form():
        require_user()
        return redirect("/sites")

    @app.post("/sites/add")
    def add_site_post():
        user = require_user()
        if not csrf_ok():
            return rejected(400)
        key = request.form.get("key", "").strip()
        if "/pair/" in key:
            key = key.rstrip("/").split("/pair/")[-1]
        if accept_claim(user, key) is None:
            return page("Sites", sites_body(user, "That key is unknown, expired, or already used."), nav("Sites"))
        return redirect("/sites")

    @app.get("/sites/new")
    def new_site():
        require_user()
        return redirect("/")

    @app.post("/sites")
    def create_site():
        require_user()
        return redirect("/")

    @app.post("/sites/<site_id>/code")
    def refresh_code(site_id):
        require_user()
        return redirect("/")

    @app.post("/sites/<site_id>/refresh")
    def refresh_site(site_id):
        user = require_user()
        if not csrf_ok():
            return rejected(400)
        row = own_site(user["id"], site_id)
        if row is None:
            return rejected(400)
        result = poke_site(g.db, row["id"], timeout=20)
        note = "checked" if result == "ok" else ("nocheck" if result == "missing" else "nocontact")
        return redirect("/?note=" + note)

    @app.post("/sites/update-all")
    def update_all():
        user = require_user()
        if not csrf_ok():
            return rejected(400)
        if not limit("stepup:" + str(user["id"]), 8, 10):
            return redirect("/?note=limited")
        typed = request.form.get("code", "").strip().replace(" ", "")
        secret = g.db.execute("SELECT totp_secret FROM users WHERE id = %s", (user["id"],)).fetchone()
        if secret is None or (not totp_matches(secret["totp_secret"], typed) and not use_recovery(user["id"], typed)):
            g.db.rollback()
            return redirect("/?note=code")
        rows = g.db.execute(
            "SELECT id, revoked_at, public_key FROM sites WHERE user_id = %s",
            (user["id"],),
        ).fetchall()
        queued = []
        waiting = 0
        for row in rows:
            if row["revoked_at"] is not None or not row["public_key"]:
                continue
            result = insert_command(g.db, user["id"], row["id"], "update", "{}")
            if result == "queued":
                queued.append(row["id"])
            elif result == "waiting":
                waiting += 1
        g.db.commit()
        for site_id in queued:
            poke_later(site_id)
        return redirect("/?note=updated&queued={}&waiting={}".format(len(queued), waiting))

    @app.get("/sites/<site_id>/revoke")
    def revoke_confirm(site_id):
        user = require_user()
        row = own_site(user["id"], site_id)
        if row is None or row["revoked_at"] is not None:
            return redirect("/sites")
        body = Markup(
            '<p>Revoke <strong>{}</strong>? Central stops accepting reports and commands from this site. The backups stay on that server.</p>'
            '<form method="post" action="/sites/{}/revoke">{}<button type="submit">Revoke this site</button> '
            '<a href="/sites?site={}">Cancel</a></form>'
        ).format(row["label"], row["id"], csrf_input(), row["id"])
        return page("Revoke", body, nav("Sites"))

    @app.post("/sites/<site_id>/revoke")
    def revoke(site_id):
        user = require_user()
        if not csrf_ok():
            return rejected(400)
        row = own_site(user["id"], site_id)
        if row is None or row["revoked_at"] is not None:
            return rejected(400)
        g.db.execute(
            "UPDATE sites SET public_key = NULL, revoked_at = now() WHERE id = %s AND user_id = %s",
            (row["id"], user["id"]),
        )
        g.db.commit()
        return redirect("/sites?site=" + site_id)

    @app.post("/sites/<site_id>/backup")
    def queue_backup(site_id):
        return queue_site_command(site_id, "backup", "{}")

    @app.post("/sites/<site_id>/update")
    def queue_update(site_id):
        return queue_site_command(site_id, "update", "{}")

    @app.post("/sites/<site_id>/schedule")
    def queue_schedule(site_id):
        try:
            hour = int(request.form.get("hour", ""))
            minute = int(request.form.get("minute", ""))
        except ValueError:
            hour, minute = -1, -1
        payload = schedule_payload(request.form.get("schedule", ""), hour, minute)
        if payload is None:
            return redirect("/sites?site=" + site_id + "&note=rejected")
        return queue_site_command(site_id, "schedule", payload)

    @app.post("/sites/<site_id>/retention")
    def queue_retention(site_id):
        try:
            local = [int(request.form.get(name, "")) for name in ("local_daily", "local_weekly", "local_monthly", "local_yearly")]
            remote = [int(request.form.get(name, "")) for name in ("remote_daily", "remote_weekly", "remote_monthly", "remote_yearly")]
        except ValueError:
            return redirect("/sites?site=" + site_id + "&note=rejected")
        payload = retention_payload(local, remote)
        if payload is None:
            return redirect("/sites?site=" + site_id + "&note=rejected")
        return queue_site_command(site_id, "retention", payload)

    @app.get("/summary")
    def summary_page():
        require_user()
        return redirect("/")

    @app.get("/reports")
    def reports_page():
        user = require_user()
        return page("Reports", reports_body(user), nav("Reports"))

    @app.post("/reports/send")
    def reports_send():
        user = require_user()
        if not csrf_ok():
            return rejected(400)
        if not smtp_configured(g.db) and not push_row(g.db)["enabled"]:
            return redirect("/reports?note=nomail")
        if not deliver(g.db, user["id"], user["email"]):
            return redirect("/reports?note=mail")
        return redirect("/reports?note=sent")

    @app.get("/settings")
    def settings_page():
        user = require_user()
        return page("Settings", settings_body(user), nav("Settings"))

    @app.post("/settings")
    def settings_save():
        user = require_user()
        if not csrf_ok():
            return rejected(400)
        period = request.form.get("period", "")
        if period not in ("daily", "weekly", "monthly"):
            return page("Settings", settings_body(user, "Choose daily, weekly, or monthly."), nav("Settings"))
        try:
            hour = int(request.form.get("hour", ""))
            weekday = int(request.form.get("weekday", ""))
            monthday = int(request.form.get("monthday", ""))
        except ValueError:
            return page("Settings", settings_body(user, "Check the hour and the day."), nav("Settings"))
        if hour < 0 or hour > 23 or weekday < 0 or weekday > 6 or monthday < 1 or monthday > 28:
            return page("Settings", settings_body(user, "Check the hour and the day."), nav("Settings"))
        enabled = request.form.get("enabled") == "1"
        include_account = request.form.get("include_account") == "1"
        extra_emails = report_addresses(request.form.get("extra_emails", ""))
        if extra_emails is None:
            return page("Settings", settings_body(user, "Check the other addresses. Use real email addresses, separated by commas."), nav("Settings"))
        if not include_account and extra_emails == "":
            return page("Settings", settings_body(user, "Enter at least one address, or keep the sign-in address."), nav("Settings"))
        g.db.execute(
            """
            INSERT INTO report_prefs (user_id, enabled, period, hour, weekday, monthday, extra_emails, include_account)
            VALUES (%s, %s, %s, %s, %s, %s, %s, %s)
            ON CONFLICT (user_id) DO UPDATE
            SET enabled = EXCLUDED.enabled, period = EXCLUDED.period, hour = EXCLUDED.hour,
                weekday = EXCLUDED.weekday, monthday = EXCLUDED.monthday,
                extra_emails = EXCLUDED.extra_emails, include_account = EXCLUDED.include_account
            """,
            (user["id"], enabled, period, hour, weekday, monthday, extra_emails, include_account),
        )
        g.db.commit()
        return redirect("/settings?note=saved")

    @app.post("/settings/smtp")
    def settings_smtp():
        user = require_user()
        if not csrf_ok():
            return rejected(400)
        error = save_smtp(g.db, request.form)
        if error:
            return page("Settings", settings_body(user, error), nav("Settings"))
        return redirect("/settings?note=smtp")

    @app.post("/settings/smtp/test")
    def settings_smtp_test():
        user = require_user()
        if not csrf_ok():
            return rejected(400)
        error = send_test_mail(g.db, request.form.get("test_to", ""))
        if error:
            return page("Settings", settings_body(user, error), nav("Settings"))
        return redirect("/settings?note=smtptest")

    @app.post("/settings/push")
    def settings_push():
        user = require_user()
        if not csrf_ok():
            return rejected(400)
        error = save_push(g.db, request.form)
        if error:
            return page("Settings", settings_body(user, error), nav("Settings"))
        return redirect("/settings?note=push")

    @app.post("/settings/push/test")
    def settings_push_test():
        user = require_user()
        if not csrf_ok():
            return rejected(400)
        error = send_test_push(g.db)
        if error:
            return page("Settings", settings_body(user, error), nav("Settings"))
        return redirect("/settings?note=pushtest")

    @app.post("/settings/templates")
    def settings_templates():
        user = require_user()
        if not csrf_ok():
            return rejected(400)
        error = save_templates(g.db, request.form, reset=False)
        if error:
            return page("Settings", settings_body(user, error), nav("Settings"))
        return redirect("/settings?note=templates")

    @app.post("/settings/templates/reset")
    def settings_templates_reset():
        user = require_user()
        if not csrf_ok():
            return rejected(400)
        save_templates(g.db, request.form, reset=True)
        return redirect("/settings?note=reset")

    @app.get("/register")
    def register_form():
        if g.user:
            return redirect("/")
        return page("Create an account", register_html(), "")

    @app.post("/register")
    def register_post():
        if not limit("register:" + client_ip(), 5, 60):
            return page("Create an account", "<p>Try again in an hour.</p>", "")
        email = clean_email(request.form.get("email", ""))
        password = request.form.get("password", "")
        if not email or password != request.form.get("confirm", "") or len(password) < 12:
            return page("Create an account", "<p>Use a real email and a password of 12 or more characters, entered twice.</p>" + register_html(), "")
        taken = g.db.execute("SELECT id FROM users WHERE email = %s", (email,)).fetchone()
        if taken is not None:
            return page("Create an account", "<p>That email already has an account. <a href=\"/login\">Sign in</a>.</p>" + register_html(), "")
        user_id = uuid.uuid4()
        secret = new_totp_secret()
        g.db.execute(
            """
            INSERT INTO users (id, email, password_hash, is_admin, totp_secret, totp_confirmed)
            VALUES (%s, %s, %s, FALSE, %s, FALSE)
            """,
            (user_id, email, HASHER.hash(password), secret),
        )
        g.db.commit()
        start_challenge(user_id, "setup")
        return redirect("/2fa/setup")

    @app.get("/join/<token>")
    def old_join(token):
        return page("Create an account", "<p>Invites are not used. <a href=\"/register\">Create an account</a>.</p>", "")

    ensure_admin(app)
    start_mailer(app)
    return app


def ensure_admin(app):
    flag = os.path.join(app.config["DATA_DIR"], "bootstrap.done")
    if os.path.exists(flag):
        return
    email = clean_email(os.environ.get("BOOTSTRAP_EMAIL", ""))
    password = os.environ.get("BOOTSTRAP_PASSWORD", "")
    if not email or len(password) < 12:
        return
    conn = connect()
    found = conn.execute("SELECT id FROM users LIMIT 1").fetchone()
    if found is None:
        conn.execute(
            "INSERT INTO users (id, email, password_hash, is_admin) VALUES (%s, %s, %s, TRUE)",
            (uuid.uuid4(), email, HASHER.hash(password)),
        )
        conn.commit()
    conn.close()
    with open(flag, "w", encoding="utf-8") as handle:
        handle.write("done\n")


def page(title, body, nav_html):
    gate = not nav_html
    brand = '<p class="brand"><img src="/static/logo.jpeg" alt="Vault Warp"></p>' if gate else ""
    html = (
        PAGE.replace("@@MODE@@", "gate" if gate else "app")
        .replace("@@TITLE@@", str(escape(title)))
        .replace("@@NAV@@", str(nav_html))
        .replace("@@BRAND@@", brand)
        .replace("@@BODY@@", str(body))
    )
    return Response(html, mimetype="text/html")


def nav(current=""):
    links = (("Summary", "/"), ("Sites", "/sites"), ("Reports", "/reports"), ("Settings", "/settings"))
    parts = []
    for label, href in links:
        mark = ' class="on"' if label == current else ""
        parts.append(Markup('<a{} href="{}">{}</a>').format(Markup(mark), href, label))
    return Markup("").join(parts) + logout_form()


def csrf_input():
    return Markup('<input type="hidden" name="csrf" value="{}">').format(g.csrf)


def logout_form():
    return Markup('<form method="post" action="/logout" style="display:inline">{}<button type="submit">Sign out</button></form>').format(csrf_input())


def flash_text():
    notes = {
        "queued": "Command queued. The site picks it up on its next check, about every five minutes.",
        "checked": "The site checked in.",
        "nocheck": "That site has not checked in yet. Open its Central tab once.",
        "nocontact": "The site did not answer.",
        "waiting": "This site already has a command waiting.",
        "code": "That authenticator code did not match.",
        "limited": "Try again in a few minutes.",
        "rejected": "That command was not queued.",
        "saved": "Report schedule saved.",
        "smtp": "SMTP saved.",
        "smtptest": "Test email sent.",
        "push": "Push settings saved.",
        "pushtest": "Test push sent.",
        "templates": "Templates saved.",
        "reset": "Templates reset.",
        "sent": "Report sent.",
        "nomail": "Mail is not set up on this server yet.",
        "mail": "The report could not be sent.",
    }
    return notes.get(request.args.get("note", ""), "")


def summary_notice():
    if request.args.get("note") != "updated":
        return flash_text()
    try:
        queued = int(request.args.get("queued", "0"))
        waiting = int(request.args.get("waiting", "0"))
    except ValueError:
        return flash_text()
    if queued < 0 or waiting < 0 or queued > 100 or waiting > 100:
        return flash_text()
    text = "Queued an update for {} sites.".format(queued)
    if waiting:
        text += " {} already had a command waiting.".format(waiting)
    return text


def central_public():
    try:
        return public_b64(current_app.config["DATA_DIR"])
    except OSError:
        return ""


def queue_site_command(site_id, action, payload):
    user = require_user()
    if not csrf_ok():
        return rejected(400)
    try:
        site_uuid = uuid.UUID(site_id)
    except ValueError:
        return rejected(400)
    row = g.db.execute(
        "SELECT id, revoked_at, public_key FROM sites WHERE id = %s AND user_id = %s",
        (site_uuid, user["id"]),
    ).fetchone()
    target = "/sites?site=" + site_id
    if row is None or row["revoked_at"] is not None or not row["public_key"]:
        return redirect(target + "&note=rejected")
    if not limit("stepup:" + str(user["id"]), 8, 10):
        return redirect(target + "&note=limited")
    typed = request.form.get("code", "").strip().replace(" ", "")
    secret = g.db.execute("SELECT totp_secret FROM users WHERE id = %s", (user["id"],)).fetchone()
    if secret is None or (not totp_matches(secret["totp_secret"], typed) and not use_recovery(user["id"], typed)):
        g.db.rollback()
        return redirect(target + "&note=code")
    result = insert_command(g.db, user["id"], row["id"], action, payload)
    if result != "queued":
        g.db.rollback()
        return redirect(target + "&note=" + ("waiting" if result == "waiting" else "rejected"))
    g.db.commit()
    poke_later(row["id"])
    return redirect(target + "&note=queued")


def report_addresses(value):
    if not isinstance(value, str):
        return None
    items = []
    for part in value.replace(";", ",").replace("\n", ",").split(","):
        part = part.strip().lower()
        if not part:
            continue
        if EMAIL.fullmatch(part) is None or len(part) > 200:
            return None
        if part not in items:
            items.append(part)
    if len(items) > 10:
        return None
    return ",".join(items)


def prefs_row(user_id):
    row = g.db.execute(
        "SELECT enabled, period, hour, weekday, monthday, extra_emails, include_account FROM report_prefs WHERE user_id = %s",
        (user_id,),
    ).fetchone()
    if row is not None:
        return row
    return {"enabled": False, "period": "weekly", "hour": 7, "weekday": 0, "monthday": 1, "extra_emails": "", "include_account": True}


def settings_body(user, error=""):
    row = prefs_row(user["id"])
    notice = Markup('<p class="bad">{}</p>').format(error) if error else Markup("")
    saved_notes = {"saved", "smtp", "smtptest", "push", "pushtest", "templates", "reset"}
    if not error and request.args.get("note") in saved_notes:
        notice = Markup('<p class="oknote">{}</p>').format(flash_text())
    days = ("Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday")
    periods = (("daily", "Daily"), ("weekly", "Weekly"), ("monthly", "Monthly"))
    period_options = Markup("").join(
        Markup('<option value="{}"{}>{}</option>').format(value, Markup(" selected") if value == row["period"] else Markup(""), label)
        for value, label in periods
    )
    day_options = Markup("").join(
        Markup('<option value="{}"{}>{}</option>').format(index, Markup(" selected") if index == row["weekday"] else Markup(""), label)
        for index, label in enumerate(days)
    )
    checked = Markup(" checked") if row["enabled"] else Markup("")
    include_account = Markup(" checked") if row["include_account"] else Markup("")
    mail = Markup("") if smtp_configured(g.db) else Markup('<p class="meta">Save a mail server below. The report schedule is kept either way.</p>')
    delivery = smtp_form(smtp_row(g.db)) + push_form(push_row(g.db)) + template_form(template_row(g.db))
    return notice + mail + Markup(
        '<form method="post" action="/settings">{}'
        '<p class="meta">Signed in as {}.</p>'
        '<label class="check"><input type="checkbox" name="include_account" value="1"{}> Send a copy to this address</label>'
        '<label>Other addresses <input class="emails" name="extra_emails" value="{}" placeholder="one@example.com, two@example.com" autocomplete="off"></label>'
        '<p class="meta">Separate addresses with commas. Leave the box checked to add these, or uncheck it and these are the only addresses.</p>'
        '<label class="check"><input type="checkbox" name="enabled" value="1"{}> Send the report on this schedule</label>'
        '<label>How often <select name="period">{}</select></label>'
        '<label>Hour, Central time <input name="hour" type="number" min="0" max="23" value="{}" required></label>'
        '<label>Weekday <select name="weekday">{}</select></label>'
        '<label>Day of the month <input name="monthday" type="number" min="1" max="28" value="{}" required></label>'
        '<p class="meta">Daily uses the hour. Weekly uses the weekday and the hour. Monthly uses the day and the hour. A report lists every site, and it leads with any site that does not have a current backup. Each site includes its schedule and how many copies it keeps.</p>'
        '<p><button type="submit">Save</button></p></form>'
    ).format(csrf_input(), user["email"], include_account, row["extra_emails"], checked, period_options, row["hour"], day_options, row["monthday"]) + delivery


def reports_body(user):
    notice = Markup("")
    note = request.args.get("note", "")
    if note == "sent":
        notice = Markup('<p class="oknote">Report sent.</p>')
    elif note in ("nomail", "mail"):
        notice = Markup('<p class="bad">{}</p>').format(flash_text())
    preview, subject, _text = report_markup(g.db, user["id"], user["email"])
    history = g.db.execute(
        """
        SELECT sent_at, ok, detail FROM report_sends
        WHERE user_id = %s ORDER BY sent_at DESC LIMIT 8
        """,
        (user["id"],),
    ).fetchall()
    rows = Markup("")
    for item in history:
        state = "Sent" if item["ok"] else "Not sent"
        rows += Markup("<tr><td>{}</td><td>{}</td><td>{}</td></tr>").format(seen_text(item["sent_at"]), state, item["detail"])
    table = Markup('<table><tr><th>When</th><th>Result</th><th>Detail</th></tr>{}</table>').format(rows) if history else Markup('<p class="meta">No reports have been sent yet.</p>')
    mail = Markup("") if smtp_configured(g.db) else Markup('<p class="meta">Mail is not set up yet. This is the report that would be sent. The mail server is on the Settings tab.</p>')
    return notice + mail + Markup(
        '<p class="meta">{}</p><form method="post" action="/reports/send">{}<p><button type="submit">Send this report now</button></p></form>'
        '<div class="site-card" style="padding:16px 18px">{}</div><h2>Sent</h2>{}'
    ).format(subject, csrf_input(), preview, table)


def login_html():
    return (
        '<form method="post" action="/login"><label>Email</label>'
        '<input name="email" type="email" autocomplete="username" required>'
        '<label>Password</label><input name="password" type="password" autocomplete="current-password" required>'
        '<p><button type="submit">Sign in</button></p></form>'
        '<p class="fine"><a href="/register">Create an account</a></p>'
    )


def register_html():
    return (
        '<form method="post" action="/register"><label>Email</label>'
        '<input name="email" type="email" autocomplete="username" required>'
        '<label>Password</label><input name="password" type="password" autocomplete="new-password" required>'
        '<label>Password again</label><input name="confirm" type="password" autocomplete="new-password" required>'
        '<p><button type="submit">Create account</button></p></form>'
        '<p class="fine"><a href="/login">Sign in</a></p>'
    )


def otpauth_uri(email, secret):
    label = quote("Vault Warp Central:" + email)
    return (
        "otpauth://totp/" + label
        + "?secret=" + quote(secret, safe="")
        + "&issuer=" + quote("Vault Warp Central")
        + "&algorithm=SHA1&digits=6&period=30"
    )


def qr_png(data):
    image = segno.make(data, error="m")
    buffer = io.BytesIO()
    image.save(buffer, kind="png", scale=10, border=4)
    return buffer.getvalue()


def setup_html(pending):
    secret = pending["totp_secret"]
    grouped = " ".join(secret[i:i + 4] for i in range(0, len(secret), 4))
    return Markup(
        "<p>Scan this with your authenticator app, then enter the 6 digit code.</p>"
        '<p><img class="qr" src="/2fa/setup.png" width="280" height="280" alt="Authenticator QR code"></p>'
        "<p>Key: <code>{}</code></p>"
        '<form method="post" action="/2fa/setup"><input type="hidden" name="csrf" value="{}">'
        '<label>Authenticator code</label><input name="code" inputmode="numeric" autocomplete="one-time-code" required>'
        '<p><button type="submit">Confirm</button></p></form>'
    ).format(grouped, pending["csrf"])


def verify_html(pending):
    return Markup(
        "<p>Enter the code from the authenticator app, or a recovery code.</p>"
        '<form method="post" action="/2fa"><input type="hidden" name="csrf" value="{}">'
        '<label>Code</label><input name="code" inputmode="numeric" autocomplete="one-time-code" required>'
        '<p><button type="submit">Continue</button></p></form>'
    ).format(pending["csrf"])


def recovery_html(codes):
    items = Markup("").join(Markup("<li><code>{}</code></li>").format(code) for code in codes)
    return Markup(
        "<p>Save these recovery codes. Each one works once. They are not shown again.</p><ul>{}</ul>"
        '<p><a class="button" href="/">Continue</a></p>'
    ).format(items)


def pair_claim(claim):
    return isinstance(claim, str) and re.fullmatch(r"[A-Za-z0-9_-]{20,120}", claim) is not None


def pair_path(path):
    return isinstance(path, str) and re.fullmatch(r"/pair/[A-Za-z0-9_-]{20,120}", path) is not None


def pairing_row(claim):
    return g.db.execute(
        """
        SELECT public_key, address, label, site_id
        FROM pairings
        WHERE claim_hash = %s AND expires_at > now()
        """,
        (hash_token(claim),),
    ).fetchone()


def pair_allow_html(claim, row, email):
    return Markup(
        "<p>You are signed in as <strong>{}</strong>.</p>"
        "<p>Allowing <strong>{}</strong> adds that site to this account. Its backup reports will show up here.</p>"
        '<form method="post" action="/pair/{}">{}<p><button type="submit">Allow</button></p></form>'
    ).format(email, row["address"], claim, csrf_input())


SHORT_SCHEDULE = {
    "off": "Off",
    "2h": "Every 2 hours",
    "4h": "Every 4 hours",
    "8h": "Every 8 hours",
    "12h": "Every 12 hours",
    "daily": "Daily",
    "weekly": "Weekly",
    "fortnightly": "Every 2 weeks",
    "monthly": "Monthly",
}


def summary_body(user, notice=""):
    rows = g.db.execute(
        """
        SELECT id, label, address, public_key, revoked_at, last_report, last_report_at, catalog, catalog_at
        FROM sites WHERE user_id = %s
        """,
        (user["id"],),
    ).fetchall()
    if not rows:
        return Markup('<p>No sites yet. Add one on the <a href="/sites">Sites</a> tab.</p>')
    attention = []
    current = []
    revoked = []
    for row in rows:
        data = report_data(row)
        if row["revoked_at"] is not None:
            revoked.append((row, data))
        elif needs_backup(row, data):
            attention.append((row, data))
        else:
            current.append((row, data))
    attention.sort(key=lambda item: (item[0]["label"] or "").lower())
    current.sort(key=lambda item: (item[0]["label"] or "").lower())
    revoked.sort(key=lambda item: (item[0]["label"] or "").lower())
    counts = Markup(
        '<div class="stats">'
        '<div class="stat"><b>{}</b><span>Sites</span></div>'
        '<div class="stat attn"><b>{}</b><span>Need a backup</span></div>'
        '<div class="stat ok"><b>{}</b><span>Current</span></div>'
        '</div>'
    ).format(len(rows), len(attention), len(current))
    banner = Markup("")
    if notice:
        kind = "oknote" if notice == "The site checked in." or notice.startswith("Queued an update") else "bad"
        banner = Markup('<p class="{}">{}</p>').format(kind, notice)
    update_all = Markup(
        '<form method="post" action="/sites/update-all" class="update-all">'
        '<p class="meta">Update every connected site to the newest Vault Warp release on GitHub. A site already on that release stays as it is.</p>'
        '{}<div class="add-line"><input class="code" name="code" inputmode="numeric" autocomplete="one-time-code" placeholder="Authenticator code" required>'
        '<button type="submit">Update all sites</button></div></form>'
    ).format(csrf_input())
    body = Markup("").join(summary_row(row, data, True) for row, data in attention)
    body += Markup("").join(summary_row(row, data, False) for row, data in current)
    body += Markup("").join(summary_row(row, data, False) for row, data in revoked)
    table = Markup(
        '<table class="summary"><tr><th>Site</th><th>Status</th><th>Last backup</th><th>Schedule</th><th>Keep</th><th></th></tr>{}</table>'
        '<p class="meta">Keep is daily, weekly, monthly, yearly. Server and remote are both shown when they differ. Check now asks that site to report in and pull a waiting command.</p>'
    ).format(body)
    return banner + update_all + counts + table


def summary_row(row, data, problem):
    mark = "attn" if problem else ""
    when = backup_line(data)
    if when == "none yet":
        when = "None yet"
    admin = admin_link(row["address"])
    if row["revoked_at"] is None and row["public_key"]:
        check = Markup('<form method="post" action="/sites/{}/refresh">{}<button type="submit">Check now</button></form>').format(row["id"], csrf_input())
    else:
        check = Markup("")
    return Markup(
        '<tr class="{}"><td class="site"><a href="/sites?site={}">{}</a><span class="addr">{}{}</span></td>'
        '<td>{}</td><td class="when">{}</td><td>{}</td><td class="keep">{}</td><td>{}</td></tr>'
    ).format(mark, row["id"], row["label"], row["address"] or "", admin, status_pill(row), when, summary_schedule(data), summary_keep(data), check)


def summary_schedule(data):
    key = data.get("schedule") if isinstance(data, dict) else ""
    words = SHORT_SCHEDULE.get(key)
    if not words:
        return "Not reported"
    clock = data.get("clock") if isinstance(data, dict) else ""
    if key in ("daily", "weekly", "fortnightly", "monthly") and isinstance(clock, str) and re.fullmatch(r"([01]\d|2[0-3]):[0-5]\d", clock):
        return words + " " + clock
    return words


def summary_keep(data):
    keep = data.get("keep") if isinstance(data, dict) else ""
    if not isinstance(keep, str) or re.fullmatch(r"\d{1,4}(,\d{1,4}){7}", keep) is None:
        return "Not reported"
    numbers = [int(part) for part in keep.split(",")]
    if any(number > 3650 for number in numbers):
        return "Not reported"
    local = " · ".join(str(number) for number in numbers[:4])
    remote = " · ".join(str(number) for number in numbers[4:])
    if local == remote:
        return local
    return Markup("Server {}<br>Remote {}").format(local, remote)


def sites_body(user, error):
    rows = g.db.execute(
        """
        SELECT id, label, address, public_key, revoked_at, last_report, last_report_at, catalog, catalog_at
        FROM sites WHERE user_id = %s
        """,
        (user["id"],),
    ).fetchall()
    kind = "oknote" if error.startswith("Command queued") else "bad"
    notice = Markup('<p class="{}">{}</p>').format(kind, error) if error else Markup("")
    form = Markup(
        '<form method="post" action="/sites/add" class="add-form">{}'
        '<p class="meta">Signed in as {}. Paste the key from the WordPress site. It joins this account.</p>'
        '<div class="add-line"><input name="key" placeholder="Connection key" autocomplete="off" required>'
        '<button type="submit">Add</button></div></form>'
    ).format(csrf_input(), user["email"])
    if not rows:
        return str(notice + form + Markup("<p>No sites yet.</p>"))
    rows.sort(key=lambda row: (site_rank(row), (row["label"] or "").lower()))
    page, chosen = site_window(rows)
    start = (page - 1) * PAGE_SIZE
    window = rows[start:start + PAGE_SIZE]
    listing = Markup("").join(site_link(row, page, str(row["id"]) == str(chosen["id"])) for row in window)
    side = Markup('<div class="site-list">{}{}</div>').format(listing, pager(page, len(rows)))
    return str(notice + form + Markup('<div class="workspace">{}{}</div>').format(side, site_card(chosen)))


def add_site_html(email, error):
    notice = Markup("<p>{}</p>").format(error) if error else Markup("")
    return notice + Markup(
        "<p>You are signed in as <strong>{}</strong>. The site joins this account.</p>"
        "<p>On the WordPress site, open Vault Warp, choose the Central tab, and create a connection key. Paste that key here. It works once.</p>"
        '<form method="post" action="/sites/add">{}<label>Connection key</label>'
        '<input name="key" autocomplete="off" required><p><button type="submit">Add site</button></p></form>'
    ).format(email, csrf_input())


def accept_claim(user, claim):
    if not pair_claim(claim):
        return None
    row = pairing_row(claim)
    if row is None or row["site_id"]:
        return None
    site_id = uuid.uuid4()
    g.db.execute(
        """
        INSERT INTO sites (id, user_id, label, address, public_key)
        VALUES (%s, %s, %s, %s, %s)
        """,
        (site_id, user["id"], row["label"], row["address"], row["public_key"]),
    )
    updated = g.db.execute(
        """
        UPDATE pairings SET site_id = %s, approved_at = now()
        WHERE claim_hash = %s AND site_id IS NULL
        RETURNING claim_hash
        """,
        (site_id, hash_token(claim)),
    ).fetchone()
    if updated is None:
        g.db.rollback()
        return None
    g.db.commit()
    return row


PLACES = {
    "local": "This server",
    "ftp": "FTP",
    "sftp": "SFTP",
    "s3": "S3",
    "gdrive": "Google Drive",
    "dropbox": "Dropbox",
}
WHERE_LABEL = {"local": "On the server", "remote": "Remote", "both": "Server and remote"}


def report_data(row):
    data = row["last_report"] or {}
    if isinstance(data, str):
        data = json.loads(data)
    return data if isinstance(data, dict) else {}


def catalog_rows(row):
    data = row["catalog"] or []
    if isinstance(data, str):
        data = json.loads(data)
    return data if isinstance(data, list) else []


PAGE_SIZE = 12


def site_window(rows):
    pages = max(1, (len(rows) + PAGE_SIZE - 1) // PAGE_SIZE)
    chosen_id = request.args.get("site", "")
    index = next((i for i, row in enumerate(rows) if str(row["id"]) == chosen_id), None)
    if index is not None:
        return index // PAGE_SIZE + 1, rows[index]
    try:
        page = int(request.args.get("page", "1"))
    except ValueError:
        page = 1
    page = min(max(page, 1), pages)
    return page, rows[(page - 1) * PAGE_SIZE]


def site_link(row, page, current):
    href = "/sites?page={}&site={}".format(page, row["id"])
    mark = "is-current" if current else ""
    return Markup('<a class="{}" href="{}"><span class="name">{}</span>{}</a>').format(mark, href, row["label"], status_pill(row))


def pager(page, count):
    pages = max(1, (count + PAGE_SIZE - 1) // PAGE_SIZE)
    if pages < 2:
        return Markup("")
    prev = Markup('<a href="/sites?page={}">Previous</a>').format(page - 1) if page > 1 else Markup("<span>Previous</span>")
    nxt = Markup('<a href="/sites?page={}">Next</a>').format(page + 1) if page < pages else Markup("<span>Next</span>")
    return Markup('<div class="pager">{}<span>{} of {}</span>{}</div>').format(prev, page, pages, nxt)


def site_rank(row):
    data = report_data(row)
    if data.get("overdue") or data.get("error") == "failed":
        return 0
    return 1


def admin_link(value, button=False):
    url = admin_url(value)
    if url == "":
        return Markup("")
    if button:
        return Markup('<a class="admin" href="{}" target="_blank" rel="noopener">WordPress admin</a>').format(url)
    return Markup(' <a class="admin-inline" href="{}" target="_blank" rel="noopener">WordPress admin</a>').format(url)


def site_card(row):
    data = report_data(row)
    meta = row["address"] or "Waiting for the first report"
    seen = "Not reported yet" if row["catalog_at"] is None else seen_text(row["catalog_at"])
    local, remote = retention_sentences(data)
    facts = Markup('<p class="meta">{}</p><p class="meta">{}</p>').format(schedule_sentence(data), local)
    if remote:
        facts += Markup('<p class="meta">{}</p>').format(remote)
    side = status_pill(row)
    if row["public_key"] and row["revoked_at"] is None:
        side += Markup('<a class="revoke" href="/sites/{}/revoke">Revoke</a>').format(row["id"])
    head = Markup(
        '<div class="site-head"><div><h2>{}</h2><p class="meta">{}</p>{}<p class="meta">Reported by the site · {}</p>{}</div><div class="site-side">{}</div></div>'
    ).format(row["label"], meta, admin_link(row["address"], button=True), seen, facts, side)
    backups = Markup('<div class="backup-wrap"><h3>Backups on {}</h3>{}</div>').format(row["label"], backup_table(row))
    return Markup('<section class="site-card">{}{}{}</section>').format(head, backups, command_panel(row, data))


def status_pill(row):
    data = report_data(row)
    if row["revoked_at"] is not None:
        return pill("Revoked", "quiet", "This account no longer accepts reports from this site.")
    if not data:
        return pill("No report", "quiet", "This site has not sent a status report yet.")
    if data.get("overdue"):
        return pill("Overdue", "late", "A backup is late for this site's schedule.")
    if data.get("ok"):
        return pill("Finished", "", "The last backup this site reported finished.")
    if data.get("error") == "failed":
        return pill("Failed", "bad", "The last backup this site reported did not finish.")
    return pill("No backup yet", "quiet", "This site has reported in, and it has not finished a backup.")


def pill(label, kind, tip):
    cls = "pill " + kind if kind else "pill"
    return Markup('<span class="{}" aria-label="{}"><span class="tip" role="tooltip">{}</span>{}</span>').format(cls, tip, tip, label)


def command_panel(row, data):
    if row["revoked_at"] is not None or not row["public_key"]:
        return Markup("")
    waiting = g.db.execute(
        """
        SELECT action FROM commands
        WHERE site_id = %s AND finished_at IS NULL AND exp >= extract(epoch FROM now())::bigint
        ORDER BY created_at LIMIT 1
        """,
        (row["id"],),
    ).fetchone()
    note = Markup("")
    if waiting is not None:
        words = {"backup": "A backup", "schedule": "A schedule change", "retention": "A retention change", "update": "An update"}.get(waiting["action"], "A command")
        note = Markup('<p class="meta">{} is waiting for the site to pick it up.</p>').format(words)
    clock = data.get("clock") if isinstance(data.get("clock"), str) else "03:00"
    hour, minute = (clock.split(":") + ["0"])[:2] if ":" in clock else ("3", "0")
    counts = [5, 4, 12, 1, 5, 4, 12, 2]
    keep = data.get("keep") if isinstance(data.get("keep"), str) else ""
    if re.fullmatch(r"\d{1,4}(,\d{1,4}){7}", keep):
        counts = [int(part) for part in keep.split(",")]
    schedule = data.get("schedule") if data.get("schedule") in ("off", "2h", "4h", "8h", "12h", "daily", "weekly", "fortnightly", "monthly") else "daily"
    options = Markup("").join(
        Markup('<option value="{}"{}>{}</option>').format(value, Markup(" selected") if value == schedule else Markup(""), label)
        for value, label in (
            ("off", "Never"),
            ("2h", "Every 2 hours"),
            ("4h", "Every 4 hours"),
            ("8h", "Every 8 hours"),
            ("12h", "Every 12 hours"),
            ("daily", "Daily"),
            ("weekly", "Weekly"),
            ("fortnightly", "Every 2 weeks"),
            ("monthly", "Monthly"),
        )
    )
    names = ("local_daily", "local_weekly", "local_monthly", "local_yearly", "remote_daily", "remote_weekly", "remote_monthly", "remote_yearly")
    numbers = Markup("").join(Markup('<input class="num" name="{}" type="number" min="0" max="3650" value="{}" required>').format(name, counts[index]) for index, name in enumerate(names))
    return Markup(
        '<div class="manage"><h3>Commands</h3>'
        '<p class="meta">The site picks these up. Central does not connect to it. Type the authenticator code to queue a change. A retention change can delete older backups on that site.</p>'
        '{}'
        '<form method="post" action="/sites/{}/backup">{}<div class="row"><input class="code" name="code" inputmode="numeric" autocomplete="one-time-code" placeholder="Authenticator code" required><button type="submit">Back up now</button></div></form>'
        '<form method="post" action="/sites/{}/update">{}<p class="meta">Install the newest Vault Warp release published on GitHub.</p><div class="row"><input class="code" name="code" inputmode="numeric" autocomplete="one-time-code" placeholder="Authenticator code" required><button type="submit">Update Vault Warp</button></div></form>'
        '<form method="post" action="/sites/{}/schedule">{}<div class="row"><label>Schedule <select name="schedule">{}</select></label>'
        '<label>Hour <input class="num" name="hour" type="number" min="0" max="23" value="{}" required></label>'
        '<label>Minute <input class="num" name="minute" type="number" min="0" max="59" value="{}" required></label>'
        '<input class="code" name="code" inputmode="numeric" autocomplete="one-time-code" placeholder="Authenticator code" required><button type="submit">Save schedule</button></div></form>'
        '<form method="post" action="/sites/{}/retention">{}<p class="meta">Days, weeks, months, years on the server, then the same four for remote storage.</p><div class="row">{}'
        '<input class="code" name="code" inputmode="numeric" autocomplete="one-time-code" placeholder="Authenticator code" required><button type="submit">Save retention</button></div></form></div>'
    ).format(note, row["id"], csrf_input(), row["id"], csrf_input(), row["id"], csrf_input(), options, hour, minute, row["id"], csrf_input(), numbers)


def backup_table(row):
    if row["catalog_at"] is None:
        return Markup('<p class="meta">This server has not reported the backups on its disk yet.</p>')
    items = []
    for item in catalog_rows(row):
        if isinstance(item, dict) and item.get("where") in ("local", "both"):
            items.append(item)
    if not items:
        return Markup('<p class="meta">No backup files on this server.</p>')
    rows = []
    for item in items:
        if not isinstance(item, dict):
            continue
        when = when_text(str(item.get("at") or ""))
        note = item.get("note") or ""
        when_cell = Markup("{}").format(when)
        if note:
            when_cell += Markup('<br><span class="note">{}</span>').format(note)
        if item.get("encrypted"):
            when_cell += Markup(' <span class="chip flag">Encrypted</span>')
        if item.get("incremental"):
            when_cell += Markup(' <span class="chip flag">Incremental</span>')
        if item.get("pinned"):
            when_cell += Markup(' <span class="chip flag">Pinned</span>')
        size = item.get("bytes") if isinstance(item.get("bytes"), int) else 0
        rows.append(Markup("<tr><td>{}</td><td>{}</td></tr>").format(when_cell, human_bytes(size)))
    if not rows:
        return Markup('<p class="meta">No backup files on this server.</p>')
    return Markup('<table class="backups"><tr><th>When</th><th>Size</th></tr>{}</table>').format(Markup("").join(rows))


def seen_text(seen):
    if seen is None:
        return "Not sent yet"
    if seen.tzinfo is None:
        seen = seen.replace(tzinfo=timezone.utc)
    return seen.strftime("%b %d, %Y · %H:%M UTC")


def when_text(stamp):
    try:
        moment = datetime.strptime(stamp, "%Y-%m-%dT%H:%M:%S+00:00").replace(tzinfo=timezone.utc)
    except ValueError:
        return stamp
    return moment.strftime("%b %d, %Y · %H:%M UTC")


def human_bytes(size):
    value = float(size)
    for unit in ("B", "KB", "MB", "GB", "TB"):
        if value < 1024 or unit == "TB":
            if unit == "B":
                return str(int(value)) + " B"
            return f"{value:.1f} {unit}"
        value /= 1024
    return str(size) + " B"


def current_user():
    token = request.cookies.get("vwcentral", "")
    if not token:
        return None
    row = g.db.execute(
        """
        SELECT users.id, users.email, users.is_admin, users.totp_confirmed, sessions.csrf
        FROM sessions JOIN users ON users.id = sessions.user_id
        WHERE sessions.token_hash = %s AND sessions.expires_at > now()
        """,
        (hash_token(token),),
    ).fetchone()
    if row is None or not row["totp_confirmed"]:
        if row is not None:
            g.db.execute("DELETE FROM sessions WHERE token_hash = %s", (hash_token(token),))
            g.db.commit()
        return None
    g.csrf = row["csrf"]
    return row


def require_user():
    if not g.user:
        return redirect_login()
    return g.user


def redirect_login():
    raise _Redirect(redirect("/login"))


class _Redirect(Exception):
    def __init__(self, response):
        self.response = response


def begin_second_factor(row):
    if not row["totp_confirmed"]:
        if not row["totp_secret"]:
            secret = new_totp_secret()
            g.db.execute("UPDATE users SET totp_secret = %s WHERE id = %s", (secret, row["id"]))
            g.db.commit()
        start_challenge(row["id"], "setup")
        return redirect("/2fa/setup")
    start_challenge(row["id"], "verify")
    return redirect("/2fa")


def start_challenge(user_id, purpose):
    token = secrets.token_urlsafe(32)
    csrf = secrets.token_urlsafe(24)
    g.db.execute("DELETE FROM pending_auth WHERE user_id = %s", (user_id,))
    g.db.execute(
        """
        INSERT INTO pending_auth (token_hash, user_id, purpose, csrf, expires_at)
        VALUES (%s, %s, %s, %s, now() + interval '10 minutes')
        """,
        (hash_token(token), user_id, purpose, csrf),
    )
    g.db.commit()
    g.challenge_cookie = token


def require_pending(purpose):
    token = request.cookies.get("vwpending", "")
    if not token:
        raise _Redirect(redirect("/login"))
    row = g.db.execute(
        """
        SELECT users.id, users.email, users.totp_secret, pending_auth.csrf, pending_auth.purpose
        FROM pending_auth JOIN users ON users.id = pending_auth.user_id
        WHERE pending_auth.token_hash = %s AND pending_auth.expires_at > now()
        """,
        (hash_token(token),),
    ).fetchone()
    if row is None or row["purpose"] != purpose or not row["totp_secret"]:
        raise _Redirect(redirect("/login"))
    g.pending_token_hash = hash_token(token)
    return row


def use_recovery(user_id, code):
    if not re.fullmatch(r"[a-f0-9]{10}", code):
        return False
    row = g.db.execute(
        """
        UPDATE recovery_codes SET used_at = now()
        WHERE user_id = %s AND code_hash = %s AND used_at IS NULL
        RETURNING code_hash
        """,
        (user_id, hash_token(code)),
    ).fetchone()
    return row is not None


def same_text(left, right):
    if not isinstance(left, str) or not isinstance(right, str) or len(left) != len(right):
        return False
    return hmac.compare_digest(left, right)


def start_session(user_id):
    token = secrets.token_urlsafe(32)
    csrf = secrets.token_urlsafe(24)
    g.db.execute(
        """
        INSERT INTO sessions (token_hash, user_id, csrf, expires_at)
        VALUES (%s, %s, %s, now() + interval '12 hours')
        """,
        (hash_token(token), user_id, csrf),
    )
    g.db.commit()
    g.pending_cookie = token
    g.clear_challenge = True


def csrf_ok():
    sent = request.form.get("csrf", "")
    return isinstance(sent, str) and hmac.compare_digest(sent, g.csrf)


def own_site(user_id, site_id):
    try:
        site_uuid = uuid.UUID(site_id)
    except ValueError:
        return None
    return g.db.execute(
        "SELECT id, label, revoked_at FROM sites WHERE id = %s AND user_id = %s",
        (site_uuid, user_id),
    ).fetchone()


def hash_token(token):
    return hashlib.sha256(token.encode("utf-8")).hexdigest()


def clean_email(value):
    value = value.strip().lower() if isinstance(value, str) else ""
    if not EMAIL.fullmatch(value) or len(value) > 200:
        return ""
    return value


def clean_label(value):
    value = " ".join(value.split()) if isinstance(value, str) else ""
    if not value or len(value) > 80:
        return ""
    return value


def check_password(stored, password):
    try:
        return HASHER.verify(stored, password)
    except (VerifyMismatchError, Exception):
        return False


def read_json(raw):
    if not raw or len(raw) > BODY_CAP:
        return None
    try:
        body = json.loads(raw.decode("utf-8"))
    except (UnicodeError, json.JSONDecodeError):
        return None
    if not isinstance(body, dict):
        return None
    return body


def decode_key(value):
    if not isinstance(value, str):
        return None
    try:
        raw = base64.b64decode(value, validate=True)
    except ValueError:
        return None
    if len(raw) != 32:
        return None
    return raw


def valid_stamp(stamp):
    if not re.fullmatch(r"\d{10}", stamp or ""):
        return False
    when = datetime.fromtimestamp(int(stamp), timezone.utc)
    return abs(datetime.now(timezone.utc) - when) <= SKEW


def signed_site(method, path, raw, bucket):
    """Return the site id when the request signature matches, and remember the nonce on g."""
    site_id = request.headers.get("X-Vault-Warp-Site", "")
    stamp = request.headers.get("X-Vault-Warp-Time", "")
    nonce = request.headers.get("X-Vault-Warp-Nonce", "")
    signature = request.headers.get("X-Vault-Warp-Signature", "")
    if not valid_stamp(stamp) or not re.fullmatch(r"[A-Za-z0-9]{32}", nonce):
        return None
    try:
        site_uuid = uuid.UUID(site_id)
        sig = base64.b64decode(signature, validate=True)
    except (ValueError, TypeError):
        return None
    if len(sig) != 64:
        return None
    row = g.db.execute(
        "SELECT public_key, revoked_at FROM sites WHERE id = %s",
        (site_uuid,),
    ).fetchone()
    if row is None or row["revoked_at"] is not None or not row["public_key"]:
        return None
    if not limit(bucket + str(site_uuid), 120, 60):
        return None
    signed = signature_message(method, path, stamp, nonce, raw)
    if not verify(row["public_key"], sig, signed):
        return None
    g.report_nonce = nonce
    return site_uuid


def remember_nonce(site_uuid):
    nonce = getattr(g, "report_nonce", "")
    if not nonce:
        return False
    inserted = g.db.execute(
        """
        INSERT INTO nonces (site_id, nonce) VALUES (%s, %s)
        ON CONFLICT DO NOTHING RETURNING nonce
        """,
        (site_uuid, nonce),
    ).fetchone()
    if inserted is None:
        g.db.rollback()
        return False
    g.db.execute("DELETE FROM nonces WHERE seen_at < now() - interval '1 day'")
    return True


def signature_message(method, path, stamp, nonce, raw):
    digest = hashlib.sha256(raw).hexdigest()
    return (method + "\n" + path + "\n" + stamp + "\n" + nonce + "\n" + digest + "\n").encode("utf-8")


def verify(public, signature, message):
    try:
        Ed25519PublicKey.from_public_bytes(bytes(public)).verify(signature, message)
        return True
    except (InvalidSignature, ValueError):
        return False


def client_ip():
    if current_app.config["TRUST_PROXY"]:
        real = request.headers.get("X-Real-Ip", "")
        if real:
            return real[:80]
    return request.remote_addr or "unknown"


def limit(bucket, maximum, minutes):
    row = g.db.execute(
        """
        INSERT INTO rate_limits (bucket, window_start, hits) VALUES (%s, now(), 1)
        ON CONFLICT (bucket) DO UPDATE SET
            hits = CASE
                WHEN rate_limits.window_start < now() - make_interval(mins => %s) THEN 1
                ELSE rate_limits.hits + 1
            END,
            window_start = CASE
                WHEN rate_limits.window_start < now() - make_interval(mins => %s) THEN now()
                ELSE rate_limits.window_start
            END
        RETURNING hits
        """,
        (bucket, minutes, minutes),
    ).fetchone()
    g.db.commit()
    return row["hits"] <= maximum


def rejected(status):
    return Response(json.dumps({"error": "rejected"}), status=status, mimetype="application/json")
