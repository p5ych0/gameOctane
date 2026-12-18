<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Http;

use Closure;
use Illuminate\Http\Request;
use P5ych0\GameIntegration\Application;
use P5ych0\GameOctane\Runtime\RequestScope;
use P5ych0\GameOctane\Runtime\WorkerIdentity;
use Symfony\Component\HttpFoundation\Response;

final readonly class RequestDiagnostics
{
    public function handle(Request $request, Closure $next): Response
    {
        $scope = app(RequestScope::class);
        $worker = app(WorkerIdentity::class);
        $application = app(Application::class);
        $backend = $application->unit->connection()->query('SELECT pg_backend_pid()')->fetchColumn();
        $response = $next($request);
        $response->headers->set('X-Worker-Pid', (string) getmypid());
        $response->headers->set('X-Worker-Id', $worker->id);
        $response->headers->set('X-Request-Scope', $scope->id);
        $response->headers->set('X-Database-Backend', (string) $backend);
        $response->headers->set('X-Transaction-Active', $application->unit->active() ? 'yes' : 'no');

        return $response;
    }
}
