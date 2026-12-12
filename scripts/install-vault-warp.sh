#!/bin/bash
# Purpose: Copy Vault Warp onto a WordPress site and activate it.
# Author: Doug Hesseltine
# Created: 2026-11-30
# Modified: 2026-12-11
# Version: 1.4.5
#
# Until the clone test server is retired, a run with no arguments updates both
# yesitsmedoug and the clone. Pass all to update every WordPress site.
#   ./scripts/install-vault-warp.sh
#   ./scripts/install-vault-warp.sh clonetest
#   ./scripts/install-vault-warp.sh all

set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"

deploy_one() {
    local alias="$1"
    local wp_path="$2"
    echo "Installing Vault Warp on ${alias} (${wp_path})"
    rsync -az --delete \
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
        "${ROOT}/" "${alias}:${wp_path}/wp-content/plugins/vault-warp/"
    ssh "${alias}" "wp --allow-root --path='${wp_path}' plugin deactivate holdfast >/dev/null 2>&1 || true
        rm -rf '${wp_path}/wp-content/plugins/holdfast'
        rm -f '${wp_path}/wp-content/mu-plugins/holdfast-restore-guard.php'
        chown -R www-data:www-data '${wp_path}/wp-content/plugins/vault-warp'
        wp --allow-root --path='${wp_path}' option delete vault_warp_migrated >/dev/null 2>&1 || true
        wp --allow-root --path='${wp_path}' plugin activate vault-warp
        wp --allow-root --path='${wp_path}' plugin get vault-warp --field=version
        for dir in '${wp_path}/wp-content/uploads' '${wp_path}/wp-content/vault-warp-private' \"\$(dirname '${wp_path}')/vault-warp-data\"; do
            if [ -d \"\$dir\" ]; then find \"\$dir\" -user root -exec chown -R www-data:www-data {} +; fi
        done
        for dir in '${wp_path}/wp-content/vault-warp-private' \"\$(dirname '${wp_path}')/vault-warp-data\"; do
            if [ -d \"\$dir\" ]; then
                chown -R www-data:www-data \"\$dir\"
                find \"\$dir\" -type d -exec chmod 0700 {} +
                find \"\$dir\" -type f -exec chmod 0600 {} +
            fi
        done"
}

targets=("$@")
if [[ ${#targets[@]} -eq 0 ]]; then
    targets=(yesitsmedoug clonetest)
elif [[ ${#targets[@]} -eq 1 && ${targets[0]} == all ]]; then
    targets=(yesitsmedoug clonetest homebartender steerage artisanwoods fillintheframe mcmarlington privaterodeo silver technologist rivetlife classicrc)
fi

echo "Targets: ${targets[*]}"
for name in "${targets[@]}"; do
    case "${name}" in
        yesitsmedoug)
            deploy_one yesitsmedoug /var/www/html
            ;;
        clonetest|clone)
            deploy_one clonetest /var/www/wordpress
            ;;
        homebartender|stirred)
            deploy_one homebartender /var/www/stirred
            ;;
        steerage)
            deploy_one steerage /var/www/wordpress
            ;;
        artisanwoods)
            deploy_one artisanwoods /var/www/html
            ;;
        fillintheframe)
            deploy_one fillintheframe /var/www/wordpress
            ;;
        mcmarlington)
            deploy_one mcmarlington /var/www/html
            ;;
        privaterodeo|myprivate)
            deploy_one privaterodeo /var/www/html
            ;;
        silver)
            deploy_one silver /var/www/html
            ;;
        technologist)
            deploy_one technologist /var/www/html
            ;;
        rivetlife|rivet)
            deploy_one rivetlife /var/www/wordpress
            ;;
        classicrc)
            deploy_one classicrc /var/www/wordpress
            ;;
        *)
            echo "Unknown target: ${name}." >&2
            exit 1
            ;;
    esac
done
