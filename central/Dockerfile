# Purpose: Image for the Vault Warp Central app. It does not include WordPress.
# Author: Doug Hesseltine
# Created: 2026-12-11
# Modified: 2026-12-11
# Version: 1.0.0

FROM python:3.12-slim

RUN useradd --system --uid 10001 --create-home app \
    && mkdir -p /data \
    && chown app:app /data

WORKDIR /opt/vaultwarp-central

COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt

COPY app ./app
COPY entrypoint.sh /entrypoint.sh
RUN chmod 755 /entrypoint.sh

EXPOSE 8080
ENTRYPOINT ["/entrypoint.sh"]
