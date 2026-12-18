#!/usr/bin/env bash
set -euo pipefail
[[ $(id -u) == "$PUID" && $EUID != 0 ]]
for package in cardgames gamePlayer gameLobby gameOctane; do
    mkdir -p "/workspace/Work/$package"
    tar -C "/sources/$package" --exclude=.git --exclude=vendor --exclude=coverage --exclude=reports --exclude=.phpunit.cache -cf - . |
        tar -C "/workspace/Work/$package" -xf -
done
mkdir -p /workspace/Work/bonus-manager/packages/p5ych0/carddeck
tar -C /sources/carddeck --exclude=.git --exclude=vendor --exclude=coverage --exclude=.phpunit.cache -cf - . |
    tar -C /workspace/Work/bonus-manager/packages/p5ych0/carddeck -xf -
cd /workspace/Work/gameOctane
composer validate --strict
composer install --no-scripts --no-interaction --prefer-dist --no-progress
composer check-platform-reqs
php artisan package:discover --no-interaction
php scripts/initialize.php
