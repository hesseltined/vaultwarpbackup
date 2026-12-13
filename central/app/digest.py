"""Purpose: Build the account-wide backup report and send it when it is due.
Author: Doug Hesseltine
Created: 2026-12-12
Modified: 2026-12-12
Version: 1.1.5

The report lists every site on the account. Sites without a current backup
come first, with the schedule and retention each site reported.
"""

import json
import re
import threading
import uuid
from datetime import datetime, timedelta, timezone
from zoneinfo import ZoneInfo

from markupsafe import Markup, escape

from app.db import connect
from app.report import admin_url
from app.delivery import deliver_report, render_message, smtp_configured, push_configured

ZONE = ZoneInfo("America/Chicago")
KEEP = re.compile(r"^\d{1,4}(,\d{1,4}){7}$")
CLOCK = re.compile(r"^([01]\d|2[0-3]):[0-5]\d$")
SCHEDULE_WORDS = {
    "off": "Automatic backups are off",
    "2h": "Every 2 hours",
    "4h": "Every 4 hours",
    "8h": "Every 8 hours",
    "12h": "Every 12 hours",
    "daily": "Daily",
    "weekly": "Weekly",
    "fortnightly": "Every 2 weeks",
    "monthly": "Monthly",
}
TIMED = {"daily", "weekly", "fortnightly", "monthly"}
UNITS = (("day", "days"), ("week", "weeks"), ("month", "months"), ("year", "years"))


def schedule_sentence(data):
    key = data.get("schedule") if isinstance(data, dict) else ""
    words = SCHEDULE_WORDS.get(key)
    if not words:
        return "Schedule has not been reported yet."
    clock = data.get("clock") if isinstance(data, dict) else ""
    if key in TIMED and isinstance(clock, str) and CLOCK.fullmatch(clock):
        return words + " at " + clock + " (site time)."
    return words + "."


def retention_sentences(data):
    parsed = parse_keep(data.get("keep") if isinstance(data, dict) else "")
    if parsed is None:
        return ("Retention has not been reported yet.", "")
    local, remote = parsed
    return (
        "On the server: " + keep_phrase(local) + ".",
        "Remote storage: " + keep_phrase(remote) + ".",
    )


def parse_keep(value):
    if not isinstance(value, str) or KEEP.fullmatch(value) is None:
        return None
    numbers = [int(part) for part in value.split(",")]
    if any(number > 3650 for number in numbers):
        return None
    return numbers[:4], numbers[4:]


def keep_phrase(counts):
    parts = []
    for count, names in zip(counts, UNITS):
        parts.append(str(count) + " " + (names[0] if count == 1 else names[1]))
    return ", ".join(parts)


def report_dict(raw):
    if isinstance(raw, dict):
        return raw
    if isinstance(raw, str):
        try:
            parsed = json.loads(raw)
        except json.JSONDecodeError:
            return {}
        return parsed if isinstance(parsed, dict) else {}
    return {}


def needs_backup(row, data):
    if row["revoked_at"] is not None:
        return False
    if not data or not data.get("ok") or data.get("overdue"):
        return True
    return False


def status_words(row, data):
    if row["revoked_at"] is not None:
        return "Revoked"
    if not data:
        return "No report"
    if data.get("overdue"):
        return "Overdue"
    if data.get("ok"):
        return "Finished"
    if data.get("error") == "failed":
        return "Failed"
    return "No backup yet"


def build_report(conn, user_id, email):
    rows = conn.execute(
        """
        SELECT label, address, revoked_at, last_report, last_report_at
        FROM sites WHERE user_id = %s
        ORDER BY label
        """,
        (user_id,),
    ).fetchall()
    attention = []
    current = []
    revoked = []
    for row in rows:
        data = report_dict(row["last_report"])
        if row["revoked_at"] is not None:
            revoked.append((row, data))
        elif needs_backup(row, data):
            attention.append((row, data))
        else:
            current.append((row, data))
    when = datetime.now(ZONE).strftime("%b %d, %Y · %H:%M Central")
    total = len(rows)
    if not attention:
        subject = "Vault Warp: all sites have a current backup" if total else "Vault Warp: no sites are connected"
        lead = "Every connected site has a current backup." if total else "No sites are connected to this account."
    else:
        subject = "Vault Warp: %d %s need a backup" % (len(attention), "site" if len(attention) == 1 else "sites")
        lead = "%d of %d sites do not have a current backup." % (len(attention), total)
    text = ["Vault Warp Central", "Account: " + email, "As of " + when, "", lead, ""]
    html_parts = [
        "<h1 style=\"font:700 20px sans-serif;color:#003575;margin:0 0 8px\">Vault Warp Central</h1>",
        "<p style=\"font:15px/1.45 sans-serif;color:#5d7380;margin:0 0 12px\">Account: %s<br>As of %s</p>" % (escape(email), escape(when)),
        "<p style=\"font:16px/1.45 sans-serif;color:#02142c;margin:0 0 16px\"><strong>%s</strong></p>" % escape(lead),
    ]
    text.append("Needs a backup")
    text.append("")
    html_parts.append(section_html("Needs a backup", attention, empty="None."))
    if not attention:
        text.append("None.")
        text.append("")
    else:
        for row, data in attention:
            text.extend(site_lines(row, data))
    text.append("Current")
    text.append("")
    html_parts.append(section_html("Current", current, empty="None."))
    if not current:
        text.append("None.")
        text.append("")
    else:
        for row, data in current:
            text.extend(site_lines(row, data))
    if revoked:
        text.append("No longer reporting")
        text.append("")
        html_parts.append(section_html("No longer reporting", revoked, empty=""))
        for row, data in revoked:
            text.extend(site_lines(row, data))
    text.append("Files stay on each site. This report is status only.")
    html_parts.append("<p style=\"font:13px/1.4 sans-serif;color:#5d7380\">Files stay on each site. This report is status only.</p>")
    table = sites_table(attention + current + revoked)
    return subject, "\n".join(text) + "\n", "".join(html_parts), len(attention), table, len(rows)


def sites_table(pairs):
    if not pairs:
        return ""
    return "".join(_site_card(row, data) for row, data in pairs)


def _site_card(row, data):
    problem = row["revoked_at"] is not None or needs_backup(row, data)
    if problem:
        bar, wash, pill_bg, pill_ink = "#e09a3e", "#fff6ec", "#f6ddb8", "#7a4b12"
    else:
        bar, wash, pill_bg, pill_ink = "#01bf69", "#e7f6ee", "#c9efd8", "#0a6b3c"
    address = row["address"] or "No address yet."
    admin = admin_url(row["address"])
    admin_html = Markup(
        '<div style="margin-top:6px;"><a href="{}" style="color:#003575;font-size:13px;font-weight:700;">WordPress admin</a></div>'
    ).format(admin) if admin else Markup("")
    backup = backup_line(data)
    if backup == "none yet":
        backup = "No backup yet."
    schedule = schedule_sentence(data)
    if schedule.startswith("Schedule has not"):
        schedule = "Schedule not reported yet."
    local, remote = retention_sentences(data)
    if local.startswith("Retention has not"):
        keep = "Retention not reported yet."
    elif remote:
        keep = local + " " + remote
    else:
        keep = local
    return str(Markup(
        "<table role=\"presentation\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" "
        "style=\"margin:0 0 10px;border-collapse:collapse;\"><tr>"
        "<td width=\"6\" bgcolor=\"{}\" style=\"background:{};font-size:0;\">&nbsp;</td>"
        "<td bgcolor=\"{}\" style=\"background:{};padding:12px 14px;\">"
        "<div style=\"font-size:16px;font-weight:700;color:#02142c;\">{}</div>"
        "<div style=\"display:inline-block;margin-top:6px;padding:2px 8px;background:{};"
        "color:{};font-size:11px;font-weight:700;letter-spacing:0.04em;\">{}</div>"
        "<div style=\"margin-top:8px;color:#003575;font-size:13px;\">{}</div>{}"
        "<div style=\"margin-top:4px;color:#02142c;font-size:14px;\">{}</div>"
        "<div style=\"margin-top:2px;color:#5d7380;font-size:13px;\">{}</div>"
        "<div style=\"color:#5d7380;font-size:13px;\">{}</div>"
        "</td></tr></table>"
    ).format(
        bar, bar, wash, wash,
        escape(row["label"]),
        pill_bg, pill_ink, escape(status_words(row, data).upper()),
        escape(address), admin_html, escape(backup), escape(schedule), escape(keep),
    ))


def site_lines(row, data):
    local, remote = retention_sentences(data)
    lines = [
        row["label"] + " — " + status_words(row, data),
        row["address"] or "(no address yet)",
    ]
    admin = admin_url(row["address"])
    if admin:
        lines.append("WordPress admin: " + admin)
    lines.extend([
        "Last backup: " + backup_line(data),
        "Schedule: " + schedule_sentence(data),
        local,
    ])
    if remote:
        lines.append(remote)
    lines.append("")
    return lines


def section_html(title, pairs, empty):
    head = "<h2 style=\"font:700 16px sans-serif;color:#012e65;border-top:4px solid #01bf69;padding-top:8px\">%s</h2>" % escape(title)
    if not pairs:
        return head + "<p style=\"font:15px sans-serif;color:#5d7380\">%s</p>" % escape(empty)
    blocks = []
    for row, data in pairs:
        local, remote = retention_sentences(data)
        blocks.append(
            "<div style=\"background:#fff;border:1px solid #c5ddd4;padding:12px 14px;margin:0 0 10px\">"
            "<strong style=\"color:#02142c\">%s</strong> "
            "<span style=\"color:#003575\">%s</span><br>"
            "<span style=\"color:#5d7380\">%s</span><br>"
            "Last backup: %s<br>Schedule: %s<br>%s<br>%s</div>"
            % (
                escape(row["label"]),
                escape(status_words(row, data)),
                escape(row["address"] or ""),
                escape(backup_line(data)),
                escape(schedule_sentence(data)),
                escape(local),
                escape(remote),
            )
        )
    return head + "".join(blocks)


def backup_line(data):
    if not data or not data.get("backup_at"):
        return "none yet"
    stamp = data.get("backup_at")
    try:
        moment = datetime.strptime(stamp, "%Y-%m-%dT%H:%M:%S+00:00").replace(tzinfo=timezone.utc)
        when = moment.strftime("%b %d, %Y · %H:%M UTC")
    except (TypeError, ValueError):
        when = "unknown"
    size = data.get("bytes") if isinstance(data.get("bytes"), int) else 0
    if data.get("ok") or data.get("error") == "failed":
        return when + " · " + human_bytes(size)
    return "none yet"


def human_bytes(size):
    value = float(size)
    for unit in ("B", "KB", "MB", "GB", "TB"):
        if value < 1024 or unit == "TB":
            if unit == "B":
                return str(int(value)) + " B"
            return "%.1f %s" % (value, unit)
        value /= 1024
    return str(size) + " B"


def report_markup(conn, user_id, email):
    subject, text, _html, attention, table, total = build_report(conn, user_id, email)
    filled_subject, filled_html = render_message(conn, email, subject, text, table, attention, total)
    return Markup(filled_html), filled_subject, text


def deliver(conn, user_id, email):
    subject, text, _html, attention, table, total = build_report(conn, user_id, email)
    ok, detail = deliver_report(conn, user_id, email, subject, text, table, attention, total)
    conn.execute(
        """
        INSERT INTO report_sends (id, user_id, ok, detail)
        VALUES (%s, %s, %s, %s)
        """,
        (uuid.uuid4(), user_id, ok, detail),
    )
    conn.commit()
    return ok


def last_slot(now_local, period, hour, weekday, monthday):
    candidate = now_local.replace(hour=hour, minute=0, second=0, microsecond=0)
    if period == "daily":
        if now_local < candidate:
            candidate -= timedelta(days=1)
        return candidate
    if period == "weekly":
        delta = (now_local.weekday() - weekday) % 7
        candidate = candidate - timedelta(days=delta)
        if now_local < candidate:
            candidate -= timedelta(days=7)
        return candidate
    day = min(max(monthday, 1), 28)
    candidate = candidate.replace(day=day)
    if now_local < candidate:
        previous = (candidate.replace(day=1) - timedelta(days=1)).replace(day=day, hour=hour, minute=0, second=0, microsecond=0)
        return previous
    return candidate


def send_due():
    conn = connect()
    try:
        if not smtp_configured(conn) and not push_configured(conn):
            return
        rows = conn.execute(
            """
            SELECT report_prefs.user_id, report_prefs.period, report_prefs.hour,
                   report_prefs.weekday, report_prefs.monthday, report_prefs.last_sent_at,
                   users.email
            FROM report_prefs
            JOIN users ON users.id = report_prefs.user_id
            WHERE report_prefs.enabled
            """
        ).fetchall()
        now_local = datetime.now(ZONE)
        for row in rows:
            slot = last_slot(now_local, row["period"], row["hour"], row["weekday"], row["monthday"])
            slot_utc = slot.astimezone(timezone.utc)
            claimed = conn.execute(
                """
                UPDATE report_prefs
                SET last_sent_at = now()
                WHERE user_id = %s AND enabled AND (last_sent_at IS NULL OR last_sent_at < %s)
                RETURNING user_id
                """,
                (row["user_id"], slot_utc),
            ).fetchone()
            conn.commit()
            if claimed is None:
                continue
            deliver(conn, row["user_id"], row["email"])
    finally:
        conn.close()


def start_mailer(app):
    if getattr(app, "_mailer_started", False):
        return
    app._mailer_started = True

    def loop():
        while True:
            threading.Event().wait(60)
            try:
                send_due()
            except Exception:
                pass

    threading.Thread(target=loop, name="vaultwarp-reports", daemon=True).start()
