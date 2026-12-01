#!/usr/bin/env bash
# Refresh SQL links in existing TYPO3 development installations.
set -euo pipefail
repo=$(cd "$(dirname "$0")/../.." && pwd)
for version in 13 14; do
    package="$repo/.Build/$version/packages/sepa_donate"
    if [ ! -d "$package" ]; then
        continue
    fi
    target="$package/ext_tables.sql"
    if [ -e "$target" ] || [ -L "$target" ]; then
        if [ ! -L "$target" ] || [ "$(readlink "$target")" != "../../../../ext_tables.sql" ]; then
            echo "Inspect the existing SQL file before updating: $target" >&2
            exit 1
        fi
    else
        ln -s ../../../../ext_tables.sql "$target"
    fi
    echo "TYPO3 $version SQL link is ready."
done
