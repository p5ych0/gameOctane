#!/usr/bin/env bash
set -euo pipefail
[[ $(id -u) == "$PUID" && $EUID != 0 ]]
mkdir -p reports
php scripts/versions.php > reports/runtime.json
composer check
