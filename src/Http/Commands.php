<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Command\CommandKind;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Profile\PlayerContext;

final readonly class Commands
{
    public function execute(Request $request, Application $app, PlayerContext $actor): JsonResponse
    {
        $data = $request->validate(['id' => 'required|string', 'target' => 'required|string', 'kind' => ['required', Rule::enum(CommandKind::class)],
            'roomRevision' => 'nullable|integer|min:0', 'itemRevision' => 'nullable|integer|min:0',
            'engineRevision' => 'nullable|integer|min:0', 'sessionId' => 'nullable|string', 'arguments' => 'present|array']);
        $command = new CommandEnvelope(new OperationId($data['id']), $data['target'], CommandKind::from($data['kind']),
            $this->revision($data, 'roomRevision'), $this->revision($data, 'itemRevision'),
            $this->revision($data, 'engineRevision'),
            $data['sessionId'] ?? null, $data['arguments']);

        return new JsonResponse($app->commands->execute($actor, $command));
    }

    private function revision(array $data, string $key): ?int
    {
        return isset($data[$key]) ? (int) $data[$key] : null;
    }
}
