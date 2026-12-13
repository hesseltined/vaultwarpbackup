"""Purpose: Send a Central report by email.
Author: Doug Hesseltine
Created: 2026-12-12
Modified: 2026-12-12
Version: 1.0.0

SMTP settings come from the environment. A missing host means mail is off.
"""

import os
import smtplib
from email.message import EmailMessage


def smtp_ready():
    return os.environ.get("SMTP_HOST", "").strip() != "" and sender_address() != ""


def sender_address():
    chosen = os.environ.get("SMTP_FROM", "").strip()
    if chosen:
        return chosen
    return os.environ.get("SMTP_USER", "").strip()


def send_mail(recipient, subject, text, html):
    host = os.environ.get("SMTP_HOST", "").strip()
    if host == "" or sender_address() == "":
        return False
    port = int(os.environ.get("SMTP_PORT", "587") or "587")
    user = os.environ.get("SMTP_USER", "").strip()
    password = os.environ.get("SMTP_PASSWORD", "")
    message = EmailMessage()
    message["From"] = sender_address()
    message["To"] = recipient
    message["Subject"] = subject
    message.set_content(text)
    message.add_alternative(html, subtype="html")
    if os.environ.get("SMTP_SSL", "") == "1":
        client = smtplib.SMTP_SSL(host, port, timeout=20)
    else:
        client = smtplib.SMTP(host, port, timeout=20)
        client.starttls()
    try:
        if user:
            client.login(user, password)
        client.send_message(message)
    finally:
        client.quit()
    return True
