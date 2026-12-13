"""Purpose: SMTP, ntfy, and the Vault Warp Central report templates.
Author: Doug Hesseltine
Created: 2026-12-12
Modified: 2026-12-12
Version: 1.0.6

Mail and push settings live in the database. A blank password or token
on save keeps the one already stored. Neither value is written to a log.
"""

import json
import os
import re
import smtplib
import ssl
import urllib.error
import urllib.request
from datetime import datetime
from email.message import EmailMessage
from urllib.parse import urlsplit, urlunsplit
from zoneinfo import ZoneInfo

from cryptography.fernet import Fernet, InvalidToken
from psycopg import sql
from markupsafe import Markup, escape

EMAIL = re.compile(r"^[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}$")
HOST = re.compile(r"^[A-Za-z0-9.-]{1,255}$")
ZONE = ZoneInfo("America/Chicago")
DEFAULT_PUSH = "https://ntfy.sh/vault-warp-central"

PRESETS = {
    "generic": {
        "label": "Generic SMTP",
        "host": "",
        "port": 587,
        "use_tls": True,
        "use_ssl": False,
        "help": "Type the server your mail host gave you.",
    },
    "microsoft365": {
        "label": "Microsoft 365 / Outlook",
        "host": "smtp.office365.com",
        "port": 587,
        "use_tls": True,
        "use_ssl": False,
        "help": "Use the full mailbox address as the username.",
    },
    "smtp2go": {
        "label": "SMTP2GO",
        "host": "mail.smtp2go.com",
        "port": 587,
        "use_tls": True,
        "use_ssl": False,
        "help": "Username and password come from SMTP2GO under SMTP Users.",
    },
    "zoho": {
        "label": "Zoho Mail",
        "host": "smtp.zoho.com",
        "port": 587,
        "use_tls": True,
        "use_ssl": False,
        "help": "For Zoho EU use smtp.zoho.eu. Enable an app-specific password if MFA is on.",
    },
    "gmail": {
        "label": "Gmail (App Password)",
        "host": "smtp.gmail.com",
        "port": 587,
        "use_tls": True,
        "use_ssl": False,
        "help": "Use a Google app password. Gmail rejects the normal account password.",
    },
    "sendgrid": {
        "label": "SendGrid SMTP",
        "host": "smtp.sendgrid.net",
        "port": 587,
        "use_tls": True,
        "use_ssl": False,
        "help": "Type apikey as the username and paste the API key as the password.",
        "username": "apikey",
    },
    "mailgun": {
        "label": "Mailgun SMTP",
        "host": "smtp.mailgun.org",
        "port": 587,
        "use_tls": True,
        "use_ssl": False,
        "help": "Use the SMTP login from the Mailgun domain settings.",
    },
    "amazon_ses": {
        "label": "Amazon SES SMTP",
        "host": "email-smtp.us-east-1.amazonaws.com",
        "port": 587,
        "use_tls": True,
        "use_ssl": False,
        "help": "Set the host to your SES region. Use the SMTP credentials, not an IAM access key.",
    },
}

CLEAR_SUBJECT = "Vault Warp: all sites have a current backup"
ATTENTION_SUBJECT = "Vault Warp: {{attention_count}} {{site_word}} need a backup"


def clear_body():
    return _shell("{{headline}}", "<p style=\"margin:0 0 12px;color:#02142c;font-size:16px;\">{{lead}}</p>", "Backup files stay on each site. This report is status only.")


def attention_body():
    return _shell("{{headline}}", "<p style=\"margin:0 0 12px;color:#02142c;font-size:16px;\">{{lead}}</p>", "Open a site card for the schedule, retention, and the backups still on that server.")


def _shell(title, intro, footer):
    return (
        "<!DOCTYPE html><html><head><meta charset=\"utf-8\">"
        "<meta name=\"color-scheme\" content=\"light only\">"
        "<meta name=\"supported-color-schemes\" content=\"light only\">"
        "</head><body bgcolor=\"#e7f6ee\" style=\"margin:0;padding:0;background:#e7f6ee;"
        "font-family:Segoe UI,Helvetica,Arial,sans-serif;\">"
        "<table role=\"presentation\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" bgcolor=\"#e7f6ee\" "
        "style=\"background:#e7f6ee;\"><tr><td align=\"center\" style=\"padding:24px 12px;\">"
        "<table role=\"presentation\" width=\"620\" cellpadding=\"0\" cellspacing=\"0\" bgcolor=\"#ffffff\" "
        "style=\"width:620px;max-width:620px;background:#ffffff;border-radius:16px;\">"
        "<tr><td bgcolor=\"#01bf69\" height=\"8\" style=\"background:#01bf69;font-size:0;line-height:0;\">&nbsp;</td></tr>"
        "<tr><td bgcolor=\"#012e65\" style=\"background:#012e65;padding:22px 26px;\">"
        "<div style=\"color:#9ad7f5;font-size:12px;letter-spacing:0.08em;font-weight:700;\">VAULT WARP CENTRAL</div>"
        "<div style=\"color:#ffffff;font-size:28px;font-weight:700;line-height:1.25;margin-top:8px;\">"
        + title +
        "</div></td></tr>"
        "<tr><td bgcolor=\"#ffffff\" style=\"background:#ffffff;padding:22px 26px;color:#02142c;\">"
        + intro +
        "<p style=\"margin:0 0 16px;color:#5d7380;font-size:13px;\">Account {{account}} · {{as_of}} · {{site_count}} sites</p>"
        "{{sites_table}}"
        "<a href=\"{{report_url}}\" style=\"display:inline-block;margin-top:8px;padding:12px 18px;background:#01bf69;"
        "color:#02142c;text-decoration:none;border-radius:8px;font-weight:700;font-size:14px;\">Open Vault Warp Central</a>"
        "</td></tr>"
        "<tr><td bgcolor=\"#f3faf6\" style=\"background:#f3faf6;padding:14px 26px;color:#5d7380;font-size:12px;text-align:center;\">"
        + footer +
        "</td></tr></table></td></tr></table></body></html>"
    )


def fernet():
    path = os.path.join(os.environ.get("DATA_DIR", "/data"), "mail.key")
    try:
        with open(path, "rb") as handle:
            raw = handle.read().strip()
    except OSError:
        raw = b""
    if not raw:
        raw = Fernet.generate_key()
        flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL
        try:
            fd = os.open(path, flags, 0o600)
        except FileExistsError:
            with open(path, "rb") as handle:
                raw = handle.read().strip()
        else:
            try:
                os.write(fd, raw)
            finally:
                os.close(fd)
    return Fernet(raw)


def seal(value):
    if not value:
        return ""
    return fernet().encrypt(value.encode("utf-8")).decode("ascii")


def open_secret(stored):
    if not stored:
        return ""
    try:
        return fernet().decrypt(stored.encode("ascii")).decode("utf-8")
    except (InvalidToken, ValueError):
        return ""


def ensure(conn):
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS smtp_settings (
            id INT PRIMARY KEY,
            provider TEXT NOT NULL DEFAULT 'zoho',
            host TEXT NOT NULL DEFAULT 'smtp.zoho.com',
            port INT NOT NULL DEFAULT 587,
            use_tls BOOLEAN NOT NULL DEFAULT TRUE,
            use_ssl BOOLEAN NOT NULL DEFAULT FALSE,
            username TEXT NOT NULL DEFAULT '',
            password_enc TEXT NOT NULL DEFAULT '',
            from_email TEXT NOT NULL DEFAULT '',
            from_name TEXT NOT NULL DEFAULT 'Vault Warp Central',
            tested_at TIMESTAMPTZ
        )
        """
    )
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS push_settings (
            id INT PRIMARY KEY,
            enabled BOOLEAN NOT NULL DEFAULT TRUE,
            url TEXT NOT NULL DEFAULT 'https://ntfy.sh/vault-warp-central',
            token_enc TEXT NOT NULL DEFAULT '',
            verify_ssl BOOLEAN NOT NULL DEFAULT TRUE,
            on_success BOOLEAN NOT NULL DEFAULT FALSE,
            on_failure BOOLEAN NOT NULL DEFAULT TRUE,
            tested_at TIMESTAMPTZ
        )
        """
    )
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS mail_templates (
            id INT PRIMARY KEY,
            email_clear BOOLEAN NOT NULL DEFAULT TRUE,
            email_attention BOOLEAN NOT NULL DEFAULT TRUE,
            public_url TEXT NOT NULL DEFAULT 'https://vaultwarp.technologist.services',
            to_addrs TEXT NOT NULL DEFAULT '',
            cc_addrs TEXT NOT NULL DEFAULT '',
            clear_subject TEXT NOT NULL DEFAULT '',
            clear_body TEXT NOT NULL DEFAULT '',
            attention_subject TEXT NOT NULL DEFAULT '',
            attention_body TEXT NOT NULL DEFAULT ''
        )
        """
    )
    conn.execute(
        """
        INSERT INTO smtp_settings (id, provider, host, from_name)
        VALUES (1, 'zoho', 'smtp.zoho.com', 'Vault Warp Central')
        ON CONFLICT (id) DO NOTHING
        """
    )
    conn.execute(
        """
        INSERT INTO push_settings (id, enabled, url)
        VALUES (1, TRUE, %s)
        ON CONFLICT (id) DO NOTHING
        """,
        (DEFAULT_PUSH,),
    )
    conn.execute(
        sql.SQL("ALTER TABLE push_settings ALTER COLUMN url SET DEFAULT {}").format(sql.Literal(DEFAULT_PUSH))
    )
    conn.execute(
        """
        INSERT INTO mail_templates (
            id, public_url, clear_subject, clear_body, attention_subject, attention_body
        ) VALUES (1, 'https://vaultwarp.technologist.services', %s, %s, %s, %s)
        ON CONFLICT (id) DO NOTHING
        """,
        (CLEAR_SUBJECT, clear_body(), ATTENTION_SUBJECT, attention_body()),
    )
    conn.execute(
        """
        UPDATE mail_templates
        SET clear_body = %s
        WHERE id = 1 AND clear_body LIKE %s
        """,
        (clear_body(), "%overflow:hidden%"),
    )
    conn.execute(
        """
        UPDATE mail_templates
        SET attention_body = %s
        WHERE id = 1 AND (attention_body LIKE %s OR attention_body LIKE %s)
        """,
        (attention_body(), "%overflow:hidden%", "%#8a3b2c%"),
    )
    conn.commit()


def smtp_row(conn):
    ensure(conn)
    return conn.execute("SELECT * FROM smtp_settings WHERE id = 1").fetchone()


def push_row(conn):
    ensure(conn)
    return conn.execute("SELECT * FROM push_settings WHERE id = 1").fetchone()


def template_row(conn):
    ensure(conn)
    return conn.execute("SELECT * FROM mail_templates WHERE id = 1").fetchone()


def smtp_configured(conn):
    row = smtp_row(conn)
    return bool(row["host"] and row["from_email"])


def push_configured(conn):
    row = push_row(conn)
    return bool(row["enabled"] and row["url"])


def save_smtp(conn, form):
    provider = form.get("provider", "")
    if provider not in PRESETS:
        return "Choose a mail provider."
    current = smtp_row(conn)
    preset = PRESETS[provider]
    host = _text(form.get("host", ""), 255)
    username = _text(form.get("username", ""), 255)
    from_email = _text(form.get("from_email", ""), 255).lower()
    from_name = _text(form.get("from_name", ""), 120) or "Vault Warp Central"
    try:
        port = int(form.get("port", ""))
    except (TypeError, ValueError):
        port = 0
    use_tls = form.get("use_tls") == "1"
    use_ssl = form.get("use_ssl") == "1"
    if provider != current["provider"]:
        host = preset["host"] or host
        port = preset["port"]
        use_tls = preset["use_tls"]
        use_ssl = preset["use_ssl"]
        if preset.get("username"):
            username = preset["username"]
    if not host or HOST.fullmatch(host) is None or ".." in host:
        return "Enter the mail server host."
    if port < 1 or port > 65535:
        return "Enter a mail server port."
    if from_email and EMAIL.fullmatch(from_email) is None:
        return "Enter a real From address."
    if use_tls and use_ssl:
        return "Choose STARTTLS or SSL, not both."
    password = form.get("password", "")
    if not isinstance(password, str):
        password = ""
    stored = current["password_enc"]
    if password != "":
        if len(password) > 200:
            return "That password is too long."
        stored = seal(password)
    conn.execute(
        """
        UPDATE smtp_settings
        SET provider = %s, host = %s, port = %s, use_tls = %s, use_ssl = %s,
            username = %s, password_enc = %s, from_email = %s, from_name = %s
        WHERE id = 1
        """,
        (provider, host, port, use_tls, use_ssl, username, stored, from_email, from_name),
    )
    conn.commit()
    return ""


def save_push(conn, form):
    current = push_row(conn)
    url = _text(form.get("url", ""), 512)
    base_topic = split_topic(url)
    if base_topic is None:
        return "Enter a full ntfy topic URL, such as https://ntfy.sh/vault-warp-central."
    token = form.get("token", "")
    if not isinstance(token, str):
        token = ""
    stored = current["token_enc"]
    if token != "":
        if len(token) > 200:
            return "That token is too long."
        stored = seal(token)
    conn.execute(
        """
        UPDATE push_settings
        SET enabled = %s, url = %s, token_enc = %s, verify_ssl = %s,
            on_success = %s, on_failure = %s
        WHERE id = 1
        """,
        (
            form.get("enabled") == "1",
            url,
            stored,
            form.get("verify_ssl") == "1",
            form.get("on_success") == "1",
            form.get("on_failure") == "1",
        ),
    )
    conn.commit()
    return ""


def save_templates(conn, form, reset=False):
    if reset:
        conn.execute(
            """
            UPDATE mail_templates
            SET clear_subject = %s, clear_body = %s, attention_subject = %s, attention_body = %s
            WHERE id = 1
            """,
            (CLEAR_SUBJECT, clear_body(), ATTENTION_SUBJECT, attention_body()),
        )
        conn.commit()
        return ""
    public_url = _text(form.get("public_url", ""), 200)
    if public_url and not public_url.startswith("https://"):
        return "The public URL has to start with https://."
    to_addrs = _addresses(form.get("to_addrs", ""))
    cc_addrs = _addresses(form.get("cc_addrs", ""))
    if to_addrs is None or cc_addrs is None:
        return "Check the To and CC addresses."
    clear_subject = _text(form.get("clear_subject", ""), 200) or CLEAR_SUBJECT
    attention_subject = _text(form.get("attention_subject", ""), 200) or ATTENTION_SUBJECT
    clear_html = form.get("clear_body", "")
    attention_html = form.get("attention_body", "")
    if not isinstance(clear_html, str) or not isinstance(attention_html, str):
        return "The template is missing."
    if len(clear_html) > 20000 or len(attention_html) > 20000:
        return "That template is too long."
    conn.execute(
        """
        UPDATE mail_templates
        SET email_clear = %s, email_attention = %s, public_url = %s, to_addrs = %s, cc_addrs = %s,
            clear_subject = %s, clear_body = %s, attention_subject = %s, attention_body = %s
        WHERE id = 1
        """,
        (
            form.get("email_clear") == "1",
            form.get("email_attention") == "1",
            public_url,
            to_addrs,
            cc_addrs,
            clear_subject,
            clear_html,
            attention_subject,
            attention_html,
        ),
    )
    conn.commit()
    return ""


def send_test_mail(conn, recipient):
    recipient = _text(recipient, 255).lower()
    if EMAIL.fullmatch(recipient) is None:
        return "Enter a real address for the test."
    if not smtp_configured(conn):
        return "Save a mail server and a From address first."
    row = template_row(conn)
    when = datetime.now(ZONE).strftime("%b %d, %Y · %H:%M Central")
    values = {
        "account": escape(recipient),
        "as_of": escape(when),
        "lead": escape("This mailbox accepted a test from Vault Warp Central."),
        "headline": escape("Mail from Vault Warp Central is working"),
        "attention_count": "0",
        "site_count": "0",
        "site_word": "sites",
        "sites_table": (
            "<table style=\"width:100%;border-collapse:collapse;margin:18px 0;font-size:14px;\">"
            "<tr><td style=\"padding:7px 0;color:#5d7380;width:38%;\">Test</td>"
            "<td style=\"padding:7px 0;\">No sites were checked for this message.</td></tr></table>"
        ),
        "report_url": escape(row["public_url"] or "https://vaultwarp.technologist.services"),
    }
    subject, html = fill_template(row["clear_subject"], row["clear_body"], values)
    try:
        _smtp_send(conn, [recipient], [], subject, "Mail from Vault Warp Central is working.\n", html)
    except Exception as exc:
        return _safe(exc, open_secret(smtp_row(conn)["password_enc"]))
    conn.execute("UPDATE smtp_settings SET tested_at = now() WHERE id = 1")
    conn.commit()
    return ""


def send_test_push(conn):
    row = push_row(conn)
    if not row["url"]:
        return "Save an ntfy topic URL first."
    link = template_row(conn)["public_url"]
    try:
        _push(conn, "Vault Warp Central", "Test push from Vault Warp Central.", link)
    except Exception as exc:
        return _safe(exc, open_secret(row["token_enc"]))
    conn.execute("UPDATE push_settings SET tested_at = now() WHERE id = 1")
    conn.commit()
    return ""


def render_message(conn, email, subject_text, plain, sites_table, attention, site_count):
    templates = template_row(conn)
    when = datetime.now(ZONE).strftime("%b %d, %Y · %H:%M Central")
    word = "site" if attention == 1 else "sites"
    values = {
        "account": escape(email),
        "as_of": escape(when),
        "lead": escape(_lead_line(plain)),
        "headline": escape(subject_text.replace("Vault Warp: ", "")),
        "attention_count": str(attention),
        "site_count": str(site_count),
        "site_word": word,
        "sites_table": sites_table,
        "report_url": escape(templates["public_url"] or "https://vaultwarp.technologist.services"),
    }
    if attention:
        return fill_template(templates["attention_subject"], templates["attention_body"], values)
    return fill_template(templates["clear_subject"], templates["clear_body"], values)


def deliver_report(conn, user_id, email, subject_text, plain, sites_table, attention, site_count):
    """Send the report by the channels that are turned on. Return (ok, detail)."""
    templates = template_row(conn)
    want_mail = templates["email_attention"] if attention else templates["email_clear"]
    push = push_row(conn)
    want_push = push["enabled"] and (push["on_failure"] if attention else push["on_success"])
    subject, html = render_message(conn, email, subject_text, plain, sites_table, attention, site_count)
    notes = []
    sent = False
    if want_mail:
        recipients = report_recipients(conn, user_id, email, templates["to_addrs"])
        if not recipients:
            notes.append("No report address is set.")
        elif not smtp_configured(conn):
            notes.append("Mail is not set up yet.")
        else:
            cc = [item for item in templates["cc_addrs"].split(",") if item]
            try:
                _smtp_send(conn, recipients, cc, subject, plain, html)
                notes.append("Mail sent.")
                sent = True
            except Exception as exc:
                notes.append(_safe(exc, open_secret(smtp_row(conn)["password_enc"])))
    if want_push:
        try:
            _push(conn, subject, _lead_line(plain), templates["public_url"])
            notes.append("Push sent.")
            sent = True
        except Exception as exc:
            notes.append(_safe(exc, open_secret(push_row(conn)["token_enc"])))
    if not want_mail and not want_push:
        notes.append("Email and push are turned off for this result.")
    return sent, " ".join(notes)[:300]


def fill_template(subject, body, values):
    return _fill(subject, values), _fill(body, values)


def _fill(template, values):
    text = template or ""
    for key, value in values.items():
        text = text.replace("{{" + key + "}}", str(value))
    return text


def _lead_line(plain):
    for line in plain.splitlines():
        if line.startswith("Every ") or line.startswith("No sites") or "do not have a current backup" in line:
            return line
    lines = [line for line in plain.splitlines() if line.strip()]
    return lines[2] if len(lines) > 2 else "Vault Warp Central report"


def _smtp_send(conn, recipients, cc, subject, plain, html):
    row = smtp_row(conn)
    if not row["host"] or not row["from_email"]:
        raise RuntimeError("Mail is not set up yet.")
    password = open_secret(row["password_enc"])
    message = EmailMessage()
    message["From"] = "%s <%s>" % (row["from_name"], row["from_email"]) if row["from_name"] else row["from_email"]
    message["To"] = ", ".join(recipients)
    if cc:
        message["Cc"] = ", ".join(cc)
    message["Subject"] = subject
    message.set_content(plain)
    message.add_alternative(html, subtype="html")
    if row["use_ssl"]:
        client = smtplib.SMTP_SSL(row["host"], int(row["port"]), timeout=20)
    else:
        client = smtplib.SMTP(row["host"], int(row["port"]), timeout=20)
        if row["use_tls"]:
            client.starttls()
    try:
        if row["username"]:
            client.login(row["username"], password)
        client.send_message(message)
    finally:
        client.quit()


def _push(conn, title, message, click):
    row = push_row(conn)
    split = split_topic(row["url"])
    if split is None:
        raise RuntimeError("The ntfy topic URL is not valid.")
    base, topic = split
    payload = {"topic": topic, "title": title[:200], "message": (message or "Vault Warp Central")[:900], "priority": 4}
    if click and click.startswith("https://"):
        payload["click"] = click
    data = json.dumps(payload).encode("utf-8")
    request = urllib.request.Request(base + "/", data=data, headers={"Content-Type": "application/json"})
    token = open_secret(row["token_enc"])
    if token:
        request.add_header("Authorization", "Bearer " + token)
    context = ssl.create_default_context() if row["verify_ssl"] else ssl._create_unverified_context()
    try:
        with urllib.request.urlopen(request, timeout=15, context=context) as response:
            if response.status >= 400:
                raise RuntimeError("ntfy did not accept the push.")
    except urllib.error.HTTPError as exc:
        raise RuntimeError("ntfy did not accept the push (%s)." % exc.code) from None


def split_topic(url):
    parts = urlsplit((url or "").strip())
    if parts.scheme not in ("http", "https") or not parts.netloc:
        return None
    segments = [segment for segment in parts.path.split("/") if segment]
    if not segments:
        return None
    prefix = "/".join(segments[:-1])
    base = urlunsplit((parts.scheme, parts.netloc, "/" + prefix if prefix else "", "", ""))
    return base.rstrip("/"), segments[-1]


def report_recipients(conn, user_id, account, also):
    row = conn.execute(
        "SELECT extra_emails, include_account FROM report_prefs WHERE user_id = %s",
        (user_id,),
    ).fetchone()
    include = True if row is None else bool(row["include_account"])
    extra = "" if row is None else (row["extra_emails"] or "")
    return _merge_recipients(account if include else "", extra, also)


def _merge_recipients(*groups):
    found = []
    for group in groups:
        for item in (group or "").split(","):
            item = item.strip().lower()
            if item and item not in found:
                found.append(item)
    return found


def _addresses(value):
    if not isinstance(value, str):
        return None
    items = []
    for part in value.split(","):
        part = part.strip().lower()
        if not part:
            continue
        if EMAIL.fullmatch(part) is None or len(part) > 200:
            return None
        if part not in items:
            items.append(part)
    return ",".join(items)


def _text(value, limit):
    if not isinstance(value, str):
        return ""
    return " ".join(value.split())[:limit]


def _safe(exc, secret):
    text = str(exc).replace("\n", " ")[:240]
    if secret and secret in text:
        text = text.replace(secret, "*****")
    return text or "The message was not accepted."


def preset_payload():
    data = {}
    for key, preset in PRESETS.items():
        data[key] = {
            "host": preset["host"],
            "port": preset["port"],
            "use_tls": preset["use_tls"],
            "use_ssl": preset["use_ssl"],
            "help": preset["help"],
            "username": preset.get("username") or "",
        }
    return Markup(json.dumps(data))


def smtp_form(row):
    cards = []
    for key, preset in PRESETS.items():
        mark = Markup(" checked") if key == row["provider"] else Markup("")
        klass = "provider on" if key == row["provider"] else "provider"
        cards.append(Markup('<label class="{}"><input type="radio" name="provider" value="{}"{}> {}</label>').format(klass, key, mark, preset["label"]))
    help_text = PRESETS.get(row["provider"], PRESETS["generic"])["help"]
    password_note = "Password is set. Leave the field blank to keep it." if row["password_enc"] else "Password is not set."
    tested = ""
    if row["tested_at"] is not None:
        tested = row["tested_at"].strftime("Last test email: %b %d, %Y, %H:%M UTC")
    tls = Markup(" checked") if row["use_tls"] else Markup("")
    ssl_on = Markup(" checked") if row["use_ssl"] else Markup("")
    return Markup(
        '<h2>SMTP</h2><form method="post" action="/settings/smtp" id="smtp-form">{}'
        '<div class="providers">{}</div><p class="meta" id="smtp-help">{}</p>'
        '<label>Host <input name="host" value="{}" autocomplete="off"></label>'
        '<label>Port <input name="port" type="number" min="1" max="65535" value="{}" class="num"></label>'
        '<label><input type="checkbox" name="use_tls" value="1"{}> STARTTLS</label>'
        '<label><input type="checkbox" name="use_ssl" value="1"{}> SSL</label>'
        '<label>Username <input name="username" value="{}" autocomplete="off"></label>'
        '<label>Password <input name="password" type="password" value="" autocomplete="new-password"></label>'
        '<p class="meta">{}</p>'
        '<label>From email <input name="from_email" type="email" value="{}"></label>'
        '<label>From name <input name="from_name" value="{}"></label>'
        '<p><button type="submit">Save SMTP</button></p></form>'
        '<form method="post" action="/settings/smtp/test" class="add-form">{}'
        '<div class="add-line"><input name="test_to" type="email" placeholder="Test address" required>'
        '<button type="submit">Send test</button></div>'
        '<p class="meta">{}</p></form>'
    ).format(
        _csrf(),
        Markup("").join(cards),
        help_text,
        row["host"],
        row["port"],
        tls,
        ssl_on,
        row["username"],
        password_note,
        row["from_email"],
        row["from_name"],
        _csrf(),
        tested,
    ) + Markup(
        '<script type="application/json" id="smtp-presets">{}</script>'
        '<script src="/static/settings.js" defer></script>'
    ).format(preset_payload())


def subscribe_line(url):
    split = split_topic(url)
    if split is None:
        return Markup("In the ntfy app, subscribe to the topic in that URL. Notifications arrive only after you subscribe.")
    base, topic = split
    host = urlsplit(base).hostname or ""
    return Markup(
        "In the ntfy app, subscribe to <strong>{}</strong> on {}. You only receive these notifications after you subscribe to that topic."
    ).format(escape(topic), escape(host))


def push_form(row):
    enabled = Markup(" checked") if row["enabled"] else Markup("")
    verify = Markup(" checked") if row["verify_ssl"] else Markup("")
    success = Markup(" checked") if row["on_success"] else Markup("")
    failure = Markup(" checked") if row["on_failure"] else Markup("")
    token_note = "Access token is set. Leave the field blank to keep it." if row["token_enc"] else "Leave this blank on a public ntfy.sh topic. A private server needs a token."
    tested = ""
    if row["tested_at"] is not None:
        tested = row["tested_at"].strftime("Last test push: %b %d, %Y, %H:%M UTC")
    return Markup(
        '<h2>Phone push (ntfy)</h2>'
        '<form method="post" action="/settings/push">{}'
        '<label class="check"><input type="checkbox" name="enabled" value="1"{}> Send push notifications</label>'
        '<label>Topic URL <input class="topic" name="url" value="{}" autocomplete="off" placeholder="{}"></label>'
        '<p class="meta">{}</p>'
        '<label>Access token <input name="token" type="password" value="" autocomplete="new-password"></label>'
        '<p class="meta">{}</p>'
        '<label class="check"><input type="checkbox" name="on_failure" value="1"{}> Push when a site needs a backup</label>'
        '<label class="check"><input type="checkbox" name="on_success" value="1"{}> Push when every site is current</label>'
        '<label class="check"><input type="checkbox" name="verify_ssl" value="1"{}> Verify TLS</label>'
        '<p><button type="submit">Save push settings</button></p></form>'
        '<form method="post" action="/settings/push/test">{}<p><button type="submit">Send test push</button></p>'
        '<p class="meta">{}</p></form>'
    ).format(_csrf(), enabled, row["url"], DEFAULT_PUSH, subscribe_line(row["url"]), token_note, failure, success, verify, _csrf(), tested)


def template_form(row):
    clear_on = Markup(" checked") if row["email_clear"] else Markup("")
    attention_on = Markup(" checked") if row["email_attention"] else Markup("")
    return Markup(
        '<h2>Email templates</h2>'
        '<p class="meta">Placeholders: {{{{headline}}}} {{{{lead}}}} {{{{account}}}} {{{{as_of}}}} {{{{attention_count}}}} {{{{site_count}}}} {{{{site_word}}}} {{{{sites_table}}}} {{{{report_url}}}}</p>'
        '<form method="post" action="/settings/templates">{}'
        '<p><label><input type="checkbox" name="email_clear" value="1"{}> Email when every site is current</label>'
        '<label><input type="checkbox" name="email_attention" value="1"{}> Email when a site needs a backup</label></p>'
        '<label>Public URL <input name="public_url" value="{}"></label>'
        '<label>To, comma-separated <input name="to_addrs" value="{}"></label>'
        '<p class="meta">These are added for every account, on top of the addresses in the report schedule.</p>'
        '<label>CC <input name="cc_addrs" value="{}"></label>'
        '<label>All current, subject <input name="clear_subject" value="{}"></label>'
        '<label>All current, HTML <textarea class="template" name="clear_body">{}</textarea></label>'
        '<label>Needs a backup, subject <input name="attention_subject" value="{}"></label>'
        '<label>Needs a backup, HTML <textarea class="template" name="attention_body">{}</textarea></label>'
        '<p><button type="submit">Save templates</button></p></form>'
        '<form method="post" action="/settings/templates/reset">{}<p><button type="submit">Reset templates</button></p></form>'
    ).format(
        _csrf(),
        clear_on,
        attention_on,
        row["public_url"],
        row["to_addrs"],
        row["cc_addrs"],
        row["clear_subject"],
        row["clear_body"],
        row["attention_subject"],
        row["attention_body"],
        _csrf(),
    )


def _csrf():
    from flask import g

    return Markup('<input type="hidden" name="csrf" value="{}">').format(g.csrf)
