"""Purpose: Start Vault Warp Central.
Author: Doug Hesseltine
Created: 2026-12-11
Modified: 2026-12-11
Version: 1.0.0
"""

from waitress import serve

from app.db import connect, migrate
from app.server import build


def main():
    conn = connect()
    migrate(conn)
    conn.close()
    app = build()
    serve(app, host="0.0.0.0", port=8080, ident="vaultwarp-central")


if __name__ == "__main__":
    main()
