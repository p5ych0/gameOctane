#!/usr/bin/env bash
set -euo pipefail
[[ $(id -u) == "$PUID" && $EUID != 0 ]]
server_root=$(mktemp -d /tmp/game-octane-XXXXXXXX)
cp -a /workspace/Work/gameOctane "$server_root/app"
export OCTANE_STATE_FILE="$server_root/state.json"
cd "$server_root/app"
if php -r 'exit(extension_loaded("pcov") ? 0 : 1);'; then
    mkdir -p "$server_root/ini" /workspace/Work/gameOctane/reports
    printf 'pcov.enabled=1\npcov.directory=%s/src\n' "$PWD" > "$server_root/ini/coverage.ini"
    printf 'auto_prepend_file=%s/scripts/coverage-start.php\n' "$PWD" >> "$server_root/ini/coverage.ini"
    export PHP_INI_SCAN_DIR=":$server_root/ini"
fi
exec php artisan octane:start --server=swoole --host=0.0.0.0 --port=8000 --workers=1 --task-workers=1 --max-requests=1000 --no-interaction
