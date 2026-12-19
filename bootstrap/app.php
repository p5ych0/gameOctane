<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Bootstrap;

use DomainException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;
use P5ych0\GameOctane\Http\RequestDiagnostics;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(api: dirname(__DIR__) . '/routes/api.php', apiPrefix: '')
    ->withMiddleware(static function (Middleware $middleware): void {
        // Preserve exact command and transfer identities until validation.
        $middleware->remove(TrimStrings::class);
        $middleware->append(RequestDiagnostics::class);
    })
    ->withExceptions(static function (Exceptions $exceptions): void {
        $exceptions->render(static fn (DomainException $error): JsonResponse => new JsonResponse(['error' => 'command_rejected'], 409));
        $exceptions->render(static fn (InvalidArgumentException $error): JsonResponse => new JsonResponse(['error' => 'invalid_input'], 422));
    })->create();
$app->useAppPath(dirname(__DIR__) . '/src');

return $app;
