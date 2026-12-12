#!/bin/bash
# Purpose: Build dist/vault-warp.zip so WordPress unpacks it into wp-content/plugins/vault-warp.
# Author: Doug Hesseltine
# Created: 2026-12-01
# Modified: 2026-12-11
# Version: 1.0.2
#
# The GitHub source archive uses the repository folder name. WordPress will
# not treat that as an update for this plugin. Attach this zip to the release.

set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
STAGE="$(mktemp -d)"
mkdir -p "${STAGE}/vault-warp" "${ROOT}/dist"

rsync -a \
    --exclude '.git/' \
    --exclude '.github/' \
    --exclude '.cursor/' \
    --exclude 'tests/' \
    --exclude 'docs/' \
    --exclude 'scripts/' \
    --exclude 'dist/' \
    --exclude 'extras/' \
    --exclude 'central/' \
    --exclude '.DS_Store' \
    --exclude 'assets/generated logo for the backup tool.png' \
    "${ROOT}/" "${STAGE}/vault-warp/"

rm -f "${ROOT}/dist/vault-warp.zip"
(
    cd "${STAGE}"
    zip -qr "${ROOT}/dist/vault-warp.zip" vault-warp
)
rm -rf "${STAGE}"
echo "Wrote ${ROOT}/dist/vault-warp.zip"
