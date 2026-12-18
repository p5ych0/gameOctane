#!/usr/bin/env bash
set -euo pipefail
[[ $(id -u) == "$PUID" && $EUID != 0 ]]
server_root=$(mktemp -d /tmp/game-octane-XXXXXXXX)
cp -a /workspace/Work/gameOctane "$server_root/app"
export OCTANE_STATE_FILE="$server_root/state.json"
cd "$server_root/app"
exec php artisan octane:start --server=swoole --host=0.0.0.0 --port=8000 --workers=1 --task-workers=1 --max-requests=1000 --no-interaction
