#!/bin/sh
# Purpose: Give the app user the data volume, then drop root.
# Author: Doug Hesseltine
# Created: 2026-12-11
# Modified: 2026-12-11
# Version: 1.0.0

set -eu
chown app:app /data
exec runuser -u app -- python -m app
