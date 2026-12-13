"""Purpose: Connect to Postgres and create the Central tables.
Author: Doug Hesseltine
Created: 2026-12-11
Modified: 2026-12-12
Version: 1.0.6
"""

import os

import psycopg
from psycopg.rows import dict_row

SCHEMA = """
CREATE TABLE IF NOT EXISTS users (
    id UUID PRIMARY KEY,
    email TEXT UNIQUE NOT NULL,
    password_hash TEXT NOT NULL,
    is_admin BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE TABLE IF NOT EXISTS sessions (
    token_hash TEXT PRIMARY KEY,
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    csrf TEXT NOT NULL,
    expires_at TIMESTAMPTZ NOT NULL
);
CREATE TABLE IF NOT EXISTS invites (
    token_hash TEXT PRIMARY KEY,
    email TEXT NOT NULL,
    expires_at TIMESTAMPTZ NOT NULL,
    used_at TIMESTAMPTZ
);
CREATE TABLE IF NOT EXISTS sites (
    id UUID PRIMARY KEY,
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    label TEXT NOT NULL,
    address TEXT NOT NULL DEFAULT '',
    public_key BYTEA,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    revoked_at TIMESTAMPTZ,
    last_report JSONB,
    last_report_at TIMESTAMPTZ
);
CREATE TABLE IF NOT EXISTS enrollments (
    code_hash TEXT PRIMARY KEY,
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    site_id UUID NOT NULL REFERENCES sites(id) ON DELETE CASCADE,
    expires_at TIMESTAMPTZ NOT NULL,
    used_at TIMESTAMPTZ
);
CREATE TABLE IF NOT EXISTS nonces (
    site_id UUID NOT NULL REFERENCES sites(id) ON DELETE CASCADE,
    nonce TEXT NOT NULL,
    seen_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (site_id, nonce)
);
CREATE TABLE IF NOT EXISTS rate_limits (
    bucket TEXT PRIMARY KEY,
    window_start TIMESTAMPTZ NOT NULL,
    hits INT NOT NULL
);
"""


def connect():
    url = os.environ["DATABASE_URL"]
    return psycopg.connect(url, row_factory=dict_row)


def migrate(conn):
    conn.execute(SCHEMA)
    columns = {
        row["column_name"]
        for row in conn.execute(
            """
            SELECT column_name FROM information_schema.columns
            WHERE table_name = 'users'
            """
        ).fetchall()
    }
    added_totp = "totp_secret" not in columns
    if added_totp:
        conn.execute("ALTER TABLE users ADD COLUMN totp_secret TEXT")
        conn.execute("ALTER TABLE users ADD COLUMN totp_confirmed BOOLEAN NOT NULL DEFAULT FALSE")
        conn.execute("DELETE FROM sessions")
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS recovery_codes (
            code_hash TEXT PRIMARY KEY,
            user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            used_at TIMESTAMPTZ
        )
        """
    )
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS pending_auth (
            token_hash TEXT PRIMARY KEY,
            user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            purpose TEXT NOT NULL,
            csrf TEXT NOT NULL,
            expires_at TIMESTAMPTZ NOT NULL
        )
        """
    )
    conn.execute("ALTER TABLE sites ADD COLUMN IF NOT EXISTS catalog JSONB")
    conn.execute("ALTER TABLE sites ADD COLUMN IF NOT EXISTS wake_url TEXT NOT NULL DEFAULT ''")
    conn.execute("ALTER TABLE sites ADD COLUMN IF NOT EXISTS wake_token TEXT NOT NULL DEFAULT ''")
    conn.execute("ALTER TABLE sites ADD COLUMN IF NOT EXISTS catalog_at TIMESTAMPTZ")
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS report_prefs (
            user_id UUID PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
            enabled BOOLEAN NOT NULL DEFAULT FALSE,
            period TEXT NOT NULL DEFAULT 'weekly',
            hour INT NOT NULL DEFAULT 7,
            weekday INT NOT NULL DEFAULT 0,
            monthday INT NOT NULL DEFAULT 1,
            extra_emails TEXT NOT NULL DEFAULT '',
            include_account BOOLEAN NOT NULL DEFAULT TRUE,
            last_sent_at TIMESTAMPTZ
        )
        """
    )
    conn.execute("ALTER TABLE report_prefs ADD COLUMN IF NOT EXISTS extra_emails TEXT NOT NULL DEFAULT ''")
    conn.execute("ALTER TABLE report_prefs ADD COLUMN IF NOT EXISTS include_account BOOLEAN NOT NULL DEFAULT TRUE")
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS report_sends (
            id UUID PRIMARY KEY,
            user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            sent_at TIMESTAMPTZ NOT NULL DEFAULT now(),
            ok BOOLEAN NOT NULL,
            detail TEXT NOT NULL DEFAULT ''
        )
        """
    )
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS commands (
            id TEXT PRIMARY KEY,
            site_id UUID NOT NULL REFERENCES sites(id) ON DELETE CASCADE,
            user_id UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            action TEXT NOT NULL,
            payload TEXT NOT NULL,
            exp BIGINT NOT NULL,
            created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
            finished_at TIMESTAMPTZ,
            ok BOOLEAN,
            detail TEXT NOT NULL DEFAULT ''
        )
        """
    )
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS pairings (
            claim_hash TEXT PRIMARY KEY,
            public_key BYTEA NOT NULL,
            address TEXT NOT NULL,
            label TEXT NOT NULL,
            expires_at TIMESTAMPTZ NOT NULL,
            site_id UUID REFERENCES sites(id),
            approved_at TIMESTAMPTZ
        )
        """
    )
    conn.commit()
