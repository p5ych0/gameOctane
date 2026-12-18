<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests\Support;

use P5ych0\GameIntegration\Application;
use PHPUnit\Framework\TestCase;

abstract class HttpTestCase extends TestCase
{
    protected Application $app;
    protected HttpClient $ada;
    protected HttpClient $bohdan;
    protected HttpClient $observer;

    protected function setUp(): void
    {
        $this->app = (new Fixtures())->seed();
        $this->ada = new HttpClient(getenv('ADA_TOKEN'));
        $this->bohdan = new HttpClient(getenv('BOHDAN_TOKEN'));
        $this->observer = new HttpClient(getenv('SPECTATOR_TOKEN'));
    }

    protected function envelope(HttpClient $actor, string $action, array $arguments = [], string $id = 'holdem-one'): array
    {
        return (new GameRequests($actor))->envelope($action, $arguments, $id);
    }

    protected function act(HttpClient $actor, string $action, array $arguments = [], string $id = 'holdem-one'): HttpResponse
    {
        $response = $actor->request('POST', '/commands', $this->envelope($actor, $action, $arguments, $id));
        self::assertSame(200, $response->status, json_encode($response->data));
        self::assertSame('no', $response->headers['x-transaction-active']);

        return $response;
    }

    protected function start(string $id = 'holdem-one'): HttpResponse
    {
        $this->act($this->ada, 'join', ['seat' => 2], $id);
        $this->act($this->bohdan, 'join', ['seat' => 5], $id);
        $this->act($this->ada, 'ready', id: $id);
        $this->act($this->bohdan, 'ready', id: $id);

        return $this->act($this->ada, 'start', id: $id);
    }
}
