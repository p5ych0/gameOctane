<?php

declare(strict_types=1);

return ['name' => 'Game Octane verification', 'env' => 'testing', 'debug' => false,
    'url' => 'http://app:8000', 'timezone' => 'UTC', 'locale' => 'en', 'fallback_locale' => 'en',
    'key' => env('APP_KEY'), 'cipher' => 'AES-256-CBC'];
