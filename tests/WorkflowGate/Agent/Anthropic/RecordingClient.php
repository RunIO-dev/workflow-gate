<?php

declare(strict_types=1);

namespace App\Tests\WorkflowGate\Agent\Anthropic;

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use WorkflowGate\Agent\ToolTimeline;

/**
 * Stands in for the bridge's model client and keeps what it was asked to send.
 */
final class RecordingClient implements ModelClientInterface
{
    /** @var list<array{messages: mixed, tools: mixed, betas: mixed, timeline_left: bool}> */
    public array $requests = [];

    public function supports(Model $model): bool
    {
        return true;
    }

    public function request(Model $model, array|string $payload, array $options = []): RawResultInterface
    {
        $this->requests[] = [
            'messages' => \is_array($payload) ? $payload['messages'] : null,
            'tools' => $options['tools'] ?? null,
            'betas' => $options['beta_features'] ?? [],
            'timeline_left' => \array_key_exists(ToolTimeline::OPTION, $options),
        ];

        return new InMemoryRawResult();
    }
}
