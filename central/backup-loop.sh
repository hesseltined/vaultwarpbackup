#!/bin/sh
# Purpose: Dump the Central database once a day and keep 14 days.
# Author: Doug Hesseltine
# Created: 2026-12-11
# Modified: 2026-12-11
# Version: 1.0.0
#
# Runs inside the backup container. The dump is a Postgres custom-format file
# on the backups volume. It does not contain WordPress backup archives.

set -eu

seconds_until_target() {
    hour=$(date -u +%H)
    minute=$(date -u +%M)
    second=$(date -u +%S)
    now=$((10#$hour * 3600 + 10#$minute * 60 + 10#$second))
    target=$((3 * 3600 + 15 * 60))
    if [ "$now" -le "$target" ]; then
        echo $((target - now))
    else
        echo $((86400 - now + target))
    fi
}

while true; do
    sleep "$(seconds_until_target)"
    stamp=$(date -u +%Y%m%d-%H%M%S)
    pg_dump --no-owner --format=custom --file="/backups/vaultwarp-${stamp}.dump"
    find /backups -name 'vaultwarp-*.dump' -mtime +14 -delete
    sleep 120
done
