"""Purpose: Invite-only dashboard and the signed report API.
Author: Doug Hesseltine
Created: 2026-12-11
Modified: 2026-12-11
Version: 1.0.1

A site enrolls once with a code, then signs each report with its own key.
The dashboard never asks for a backup archive or a remote password.
"""

import base64
import hashlib
import hmac
import json
import os
import re
import secrets
import uuid
from datetime import datetime, timedelta, timezone

from argon2 import PasswordHasher
from argon2.exceptions import VerifyMismatchError
from cryptography.exceptions import InvalidSignature
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PublicKey
from flask import Flask, Response, current_app, g, redirect, request
from markupsafe import Markup, escape

from app.db import connect
from app.report import address as clean_address
from app.report import report as clean_report

HASHER = PasswordHasher()
EMAIL = re.compile(r"^[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}$")
BODY_CAP = 4096
SKEW = timedelta(minutes=5)

PAGE = """<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>@@TITLE@@</title>
<style>
body { margin: 0; font: 16px/1.45 Georgia, serif; color: #142033; background: #f4f7fb; }
header, main { width: min(880px, calc(100% - 32px)); margin: 0 auto; }
header { display: flex; justify-content: space-between; align-items: baseline; padding: 22px 0 8px; }
a { color: #003575; }
h1 { font-size: 1.6rem; margin: 0.4rem 0 1rem; }
table { width: 100%; border-collapse: collapse; background: #fff; }
th, td { text-align: left; padding: 8px 10px; border-bottom: 1px solid #d5dde8; vertical-align: top; }
form { background: #fff; border: 1px solid #d5dde8; padding: 16px; margin: 0 0 16px; }
label { display: block; margin: 10px 0 4px; }
input { font: inherit; width: min(420px, 100%); padding: 6px 8px; }
button, .button { font: 15px/1.2 sans-serif; background: #003575; color: #fff; border: 0; padding: 8px 12px; text-decoration: none; display: inline-block; }
.late { color: #8a5a00; }
.bad { color: #8f2d2d; }
.ok { color: #1f7a4d; }
code { font-family: ui-monospace, monospace; }
</style>
</head>
<body>
<header><a href="/">Vault Warp Central</a><nav>@@NAV@@</nav></header>
<main><h1>@@TITLE@@</h1>@@BODY@@</main>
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
        token = getattr(g, "pending_cookie", "")
        if token:
            resp.set_cookie(
                "vwcentral",
                token,
                max_age=12 * 3600,
                httponly=True,
                secure=app.config["PUBLIC_BASE_URL"].startswith("https://"),
                samesite="Lax",
                path="/",
            )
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
        g.db.execute(
            """
            UPDATE sites
            SET address = %s, last_report = %s::jsonb, last_report_at = now()
            WHERE id = %s AND revoked_at IS NULL
            """,
            (cleaned["address"], json.dumps(cleaned), site_uuid),
        )
        g.db.commit()
        return Response(
            json.dumps({"ok": True, "canonical_url": app.config["PUBLIC_BASE_URL"]}),
            mimetype="application/json",
        )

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
            row = g.db.execute("SELECT id, password_hash FROM users WHERE email = %s", (email,)).fetchone()
        if row is None or not check_password(row["password_hash"], password):
            return page("Sign in", "<p>That email or password did not match.</p>" + login_html(), "")
        start_session(row["id"])
        return redirect("/")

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
        resp.delete_cookie("vwcentral")
        return resp

    @app.get("/")
    def home():
        user = require_user()
        rows = g.db.execute(
            """
            SELECT id, label, address, public_key, revoked_at, last_report, last_report_at
            FROM sites WHERE user_id = %s ORDER BY label
            """,
            (user["id"],),
        ).fetchall()
        body = ['<p><a class="button" href="/sites/new">Add a site</a></p>']
        if not rows:
            body.append("<p>No sites yet. Add one, then paste the code into Vault Warp.</p>")
        else:
            body.append("<table><tr><th>Site</th><th>Last backup</th><th>Seen</th></tr>")
            for row in rows:
                body.append(str(Markup("<tr><td>{}</td><td>{}</td><td>{}</td></tr>").format(site_cell(row), backup_cell(row), seen_cell(row))))
            body.append("</table>")
        return page("Sites", "".join(body), nav())

    @app.get("/sites/new")
    def new_site():
        require_user()
        return page("Add a site", site_form(), nav())

    @app.post("/sites")
    def create_site():
        user = require_user()
        if not csrf_ok():
            return rejected(400)
        label = clean_label(request.form.get("label", ""))
        if not label:
            return page("Add a site", "<p>Give the site a name.</p>" + site_form(), nav())
        site_id = uuid.uuid4()
        g.db.execute(
            "INSERT INTO sites (id, user_id, label) VALUES (%s, %s, %s)",
            (site_id, user["id"], label),
        )
        code = new_code(user["id"], site_id)
        g.db.commit()
        return page("Enrollment code", code_html(label, code), nav())

    @app.post("/sites/<site_id>/code")
    def refresh_code(site_id):
        user = require_user()
        if not csrf_ok():
            return rejected(400)
        row = own_site(user["id"], site_id)
        if row is None:
            return rejected(400)
        code = new_code(user["id"], row["id"])
        g.db.commit()
        return page("Enrollment code", code_html(row["label"], code), nav())

    @app.post("/sites/<site_id>/revoke")
    def revoke(site_id):
        user = require_user()
        if not csrf_ok():
            return rejected(400)
        row = own_site(user["id"], site_id)
        if row is None:
            return rejected(400)
        g.db.execute(
            "UPDATE sites SET public_key = NULL, revoked_at = now() WHERE id = %s AND user_id = %s",
            (row["id"], user["id"]),
        )
        g.db.commit()
        return redirect("/")

    @app.get("/invites")
    def invites():
        user = require_user()
        if not user["is_admin"]:
            return rejected(400)
        return page("Invite", invite_form(), nav())

    @app.post("/invites")
    def invite_post():
        user = require_user()
        if not user["is_admin"] or not csrf_ok():
            return rejected(400)
        email = clean_email(request.form.get("email", ""))
        if not email:
            return page("Invite", "<p>Enter an email address.</p>" + invite_form(), nav())
        token = secrets.token_urlsafe(32)
        g.db.execute(
            """
            INSERT INTO invites (token_hash, email, expires_at)
            VALUES (%s, %s, now() + interval '7 days')
            """,
            (hash_token(token), email),
        )
        g.db.commit()
        link = app.config["PUBLIC_BASE_URL"] + "/join/" + token
        body = "<p>This link works once and expires in 7 days.</p><p><code>" + escape(link) + "</code></p>"
        return page("Invite", body, nav())

    @app.get("/join/<token>")
    def join_form(token):
        if invite_row(token) is None:
            return page("Join", "<p>That invite is no longer valid.</p>", "")
        return page("Choose a password", join_html(token), "")

    @app.post("/join/<token>")
    def join_post(token):
        row = invite_row(token)
        if row is None:
            return page("Join", "<p>That invite is no longer valid.</p>", "")
        password = request.form.get("password", "")
        if password != request.form.get("confirm", "") or len(password) < 12:
            return page("Choose a password", "<p>Use 12 or more characters, and enter the password twice.</p>" + join_html(token), "")
        user_id = uuid.uuid4()
        g.db.execute(
            "INSERT INTO users (id, email, password_hash, is_admin) VALUES (%s, %s, %s, FALSE)",
            (user_id, row["email"], HASHER.hash(password)),
        )
        g.db.execute("UPDATE invites SET used_at = now() WHERE token_hash = %s", (hash_token(token),))
        g.db.commit()
        start_session(user_id)
        return redirect("/")

    ensure_admin(app)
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
    html = PAGE.replace("@@TITLE@@", str(escape(title))).replace("@@NAV@@", str(nav_html)).replace("@@BODY@@", str(body))
    return Response(html, mimetype="text/html")


def nav():
    user = g.user
    links = str(logout_form())
    if user and user["is_admin"]:
        links = '<a href="/invites">Invite</a> ' + links
    return links


def csrf_input():
    return Markup('<input type="hidden" name="csrf" value="{}">').format(g.csrf)


def logout_form():
    return Markup('<form method="post" action="/logout" style="display:inline">{}<button type="submit">Sign out</button></form>').format(csrf_input())


def login_html():
    return (
        '<form method="post" action="/login"><label>Email</label>'
        '<input name="email" type="email" autocomplete="username" required>'
        '<label>Password</label><input name="password" type="password" autocomplete="current-password" required>'
        '<p><button type="submit">Sign in</button></p></form>'
    )


def site_form():
    return Markup(
        '<form method="post" action="/sites">{}<label>Name</label><input name="label" maxlength="80" required>'
        '<p><button type="submit">Create enrollment code</button></p></form>'
    ).format(csrf_input())


def code_html(label, code):
    return Markup(
        "<p>Paste this into Vault Warp on <strong>{}</strong>. "
        "It works once and expires in 15 minutes. It is not shown again.</p>"
        "<p><code>{}</code></p>"
        "<p>The server address is <code>{}</code>.</p>"
    ).format(label, code, g_public())


def invite_form():
    return Markup(
        '<form method="post" action="/invites">{}<label>Email</label><input name="email" type="email" required>'
        '<p><button type="submit">Create invite</button></p></form>'
    ).format(csrf_input())


def join_html(token):
    return Markup(
        '<form method="post" action="/join/{}">'
        '<label>Password</label><input name="password" type="password" autocomplete="new-password" required>'
        '<label>Password again</label><input name="confirm" type="password" autocomplete="new-password" required>'
        '<p><button type="submit">Create account</button></p></form>'
    ).format(token)


def site_cell(row):
    state = "Waiting for the plugin" if not row["public_key"] else "Connected"
    if row["revoked_at"] is not None:
        state = "Revoked"
    html = Markup("<strong>{}</strong><br>{}<br>{}").format(row["label"], row["address"] or "", state)
    html += Markup('<form method="post" action="/sites/{}/code">{}<button type="submit">New code</button></form>').format(row["id"], csrf_input())
    if row["public_key"] and row["revoked_at"] is None:
        html += Markup('<form method="post" action="/sites/{}/revoke">{}<button type="submit">Revoke</button></form>').format(row["id"], csrf_input())
    return html


def backup_cell(row):
    data = row["last_report"] or {}
    if isinstance(data, str):
        data = json.loads(data)
    if not data:
        return "No report yet"
    when = data.get("backup_at") or "No backup yet"
    if data.get("ok"):
        mark = Markup('<span class="ok">Finished</span>')
    elif data.get("error") == "none":
        mark = Markup("No backup yet")
        when = ""
    else:
        mark = Markup('<span class="bad">Failed</span>')
    extra = Markup(' <span class="late">Overdue</span>') if data.get("overdue") else Markup("")
    return Markup("{}{}<br>{}<br>{}").format(mark, extra, when, str(data.get("schedule") or ""))


def seen_cell(row):
    seen = row["last_report_at"]
    if seen is None:
        return "Never"
    if seen.tzinfo is None:
        seen = seen.replace(tzinfo=timezone.utc)
    age = datetime.now(timezone.utc) - seen
    text = seen.strftime("%Y-%m-%d %H:%M UTC")
    if age > timedelta(hours=26):
        return Markup('<span class="late">{}</span>').format(text)
    return Markup("{}").format(text)


def g_public():
    return current_app.config["PUBLIC_BASE_URL"]


def current_user():
    token = request.cookies.get("vwcentral", "")
    if not token:
        return None
    row = g.db.execute(
        """
        SELECT users.id, users.email, users.is_admin, sessions.csrf
        FROM sessions JOIN users ON users.id = sessions.user_id
        WHERE sessions.token_hash = %s AND sessions.expires_at > now()
        """,
        (hash_token(token),),
    ).fetchone()
    if row is None:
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


def csrf_ok():
    sent = request.form.get("csrf", "")
    return isinstance(sent, str) and hmac.compare_digest(sent, g.csrf)


def new_code(user_id, site_id):
    g.db.execute("DELETE FROM enrollments WHERE site_id = %s AND used_at IS NULL", (site_id,))
    code = secrets.token_urlsafe(32)
    g.db.execute(
        """
        INSERT INTO enrollments (code_hash, user_id, site_id, expires_at)
        VALUES (%s, %s, %s, now() + interval '15 minutes')
        """,
        (hashlib.sha256(code.encode("utf-8")).hexdigest(), user_id, site_id),
    )
    return code


def own_site(user_id, site_id):
    try:
        site_uuid = uuid.UUID(site_id)
    except ValueError:
        return None
    return g.db.execute(
        "SELECT id, label FROM sites WHERE id = %s AND user_id = %s",
        (site_uuid, user_id),
    ).fetchone()


def invite_row(token):
    if not token or len(token) > 200:
        return None
    return g.db.execute(
        """
        SELECT email FROM invites
        WHERE token_hash = %s AND used_at IS NULL AND expires_at > now()
        """,
        (hash_token(token),),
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
