<?php

declare(strict_types=1);

namespace WorkflowGate\Agent\Anthropic;

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\Result\RawResultInterface;
use WorkflowGate\Agent\ToolTimeline;

/**
 * Sends the tool changes of a run the way Anthropic documents them for models
 * with preserved thinking: every tool is declared on the first request, tools
 * that are not offered yet with defer_loading, and each change is a system
 * message with tool_addition and tool_removal blocks at the point in the
 * conversation where it happened. The tools array never changes, so earlier
 * thinking stays valid and the prompt cache is kept.
 *
 * Wraps the model client of the Symfony AI Anthropic bridge and changes nothing
 * for requests without a ToolTimeline.
 *
 * @see https://platform.claude.com/docs/en/build-with-claude/preserved-thinking/change-tools-or-instructions
 */
final readonly class ToolChangesModelClient implements ModelClientInterface
{
    public const BETA = 'inline-tools-2026-09-15';

    /**
     * The models that accept tool changes in messages (mid-conversation system messages).
     */
    private const MODELS = [
        'claude-fable-5', 'claude-fable-5-1', 'claude-fable-5-2',
        'claude-mythos-5', 'claude-mythos-5-1', 'claude-mythos-5-2',
        'claude-opus-4-8', 'claude-opus-5', 'claude-opus-5-5',
        'claude-sonnet-5-5', 'claude-haiku-5-5',
    ];

    public function __construct(
        private ModelClientInterface $inner,
    ) {
    }

    public static function supportsModel(string $model): bool
    {
        return \in_array($model, self::MODELS, true);
    }

    public function supports(Model $model): bool
    {
        return $this->inner->supports($model);
    }

    public function request(Model $model, array|string $payload, array $options = []): RawResultInterface
    {
        $timeline = $options[ToolTimeline::OPTION] ?? null;
        unset($options[ToolTimeline::OPTION]);
        if (!$timeline instanceof ToolTimeline || !\is_array($payload) || !\is_array($options['tools'] ?? null)) {
            return $this->inner->request($model, $payload, $options);
        }

        /** @var list<array<string, mixed>> $messages */
        $messages = $payload['messages'] ?? [];
        /** @var list<array<string, mixed>> $tools */
        $tools = $options['tools'];
        $timeline->record(\count($messages), array_map(static fn (array $tool): string => (string) $tool['name'], $tools));

        $options['tools'] = $this->declare($tools, $timeline->initial());
        $payload['messages'] = $this->insertChanges($messages, $timeline->changes());
        $options['beta_features'] = array_values(array_unique([...($options['beta_features'] ?? []), self::BETA]));

        return $this->inner->request($model, $payload, $options);
    }

    /**
     * Defers the tools not offered at the start and puts them first: the bridge
     * marks the last tool for caching, and a deferred tool cannot carry that mark.
     *
     * @param list<array<string, mixed>> $tools
     * @param list<string>               $initial
     *
     * @return list<array<string, mixed>>
     */
    private function declare(array $tools, array $initial): array
    {
        $deferred = [];
        $offered = [];
        foreach ($tools as $tool) {
            if (\in_array($tool['name'], $initial, true)) {
                $offered[] = $tool;
            } else {
                $deferred[] = $tool + ['defer_loading' => true];
            }
        }

        return [...$deferred, ...$offered];
    }

    /**
     * @param list<array<string, mixed>>                                          $messages
     * @param list<array{position: int, add: list<string>, remove: list<string>}> $changes
     *
     * @return list<array<string, mixed>>
     */
    private function insertChanges(array $messages, array $changes): array
    {
        foreach (array_reverse($changes) as $change) {
            $blocks = [];
            foreach ($change['remove'] as $name) {
                $blocks[] = ['type' => 'tool_removal', 'tool' => ['type' => 'tool_reference', 'name' => $name]];
            }
            foreach ($change['add'] as $name) {
                $blocks[] = ['type' => 'tool_addition', 'tool' => ['type' => 'tool_reference', 'name' => $name]];
            }
            array_splice($messages, $change['position'], 0, [['role' => 'system', 'content' => $blocks]]);
        }

        return $messages;
    }
}
