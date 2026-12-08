<?php

declare(strict_types=1);

namespace WorkflowGate\Agent;

/**
 * Remembers, for one agent run, which tools were offered at the start and where
 * in the conversation the offer changed.
 *
 * Models with preserved thinking bind their thinking to the tool list it was
 * created with, so the tool list of a run must not change. The changes are sent
 * as messages at the point in the conversation where they happened instead, and
 * sent again at the same point on every later request.
 */
final class ToolTimeline
{
    /** The option under which LiveToolsPlatform hands the timeline to the model client. */
    public const OPTION = 'workflow_gate_tool_timeline';

    /** @var list<string> */
    private array $enabled = [];

    /** @var list<string>|null */
    private ?array $initial = null;

    /** @var list<string> */
    private array $current = [];

    /** @var list<array{position: int, add: list<string>, remove: list<string>, before: list<string>}> */
    private array $changes = [];

    /**
     * The tools the workflow enables right now, set before each model call.
     *
     * @param list<string> $names
     */
    public function enable(array $names): void
    {
        $this->enabled = $names;
    }

    /**
     * Records the request about to be sent: the first one fixes the initial offer,
     * a later one with other enabled tools adds a change after its last message.
     *
     * @param int          $position the number of messages in the request
     * @param list<string> $declared every tool the request declares
     */
    public function record(int $position, array $declared): void
    {
        $last = array_key_last($this->changes);
        if (null !== $last && $position < $this->changes[$last]['position']) {
            throw new \LogicException(\sprintf('A request with %d messages cannot follow one with %d: a ToolTimeline belongs to one conversation.', $position, $this->changes[$last]['position']));
        }

        // Only declared tools can be offered.
        $enabled = array_values(array_intersect($this->enabled, $declared));

        if (null === $this->initial) {
            // At least one declared tool must not be deferred, so when nothing is
            // enabled at the start, all are declared and withdrawn right away.
            $this->initial = [] === $enabled ? $declared : $enabled;
            $this->current = $this->initial;
        }

        // A request sent again at the same position replaces the change made there.
        if (null !== $last && $this->changes[$last]['position'] === $position) {
            $this->current = $this->changes[$last]['before'];
            array_pop($this->changes);
        }

        $add = array_values(array_diff($enabled, $this->current));
        $remove = array_values(array_diff($this->current, $enabled));
        if ([] === $add && [] === $remove) {
            return;
        }

        $this->changes[] = ['position' => $position, 'add' => $add, 'remove' => $remove, 'before' => $this->current];
        $this->current = $enabled;
    }

    /**
     * @return list<string>
     */
    public function initial(): array
    {
        return $this->initial ?? [];
    }

    /**
     * @return list<array{position: int, add: list<string>, remove: list<string>}>
     */
    public function changes(): array
    {
        return array_map(static fn (array $change): array => ['position' => $change['position'], 'add' => $change['add'], 'remove' => $change['remove']], $this->changes);
    }
}
