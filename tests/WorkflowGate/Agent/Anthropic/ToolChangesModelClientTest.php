<?php

declare(strict_types=1);

namespace App\Tests\WorkflowGate\Agent\Anthropic;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Model;
use WorkflowGate\Agent\Anthropic\ToolChangesModelClient;
use WorkflowGate\Agent\ToolTimeline;

final class ToolChangesModelClientTest extends TestCase
{
    private const DECLARED = ['cancel_order', 'ship_order', 'refund_order'];

    private RecordingClient $inner;
    private ToolChangesModelClient $client;
    private ToolTimeline $timeline;

    protected function setUp(): void
    {
        $this->inner = new RecordingClient();
        $this->client = new ToolChangesModelClient($this->inner);
        $this->timeline = new ToolTimeline();
    }

    public function testTheToolsArrayStaysTheSameAndChangesAreAppendedWhereTheyHappened(): void
    {
        [$u1, $a1, $u2, $a2, $u3] = [self::user('u1'), self::assistant('a1'), self::user('u2'), self::assistant('a2'), self::user('u3')];

        // Draft: only cancel_order is offered.
        $this->send(['cancel_order'], [$u1]);
        // Still a draft after a tool round.
        $this->send(['cancel_order'], [$u1, $a1, $u2]);
        // Paid: ship_order and refund_order instead of cancel_order.
        $this->send(['ship_order', 'refund_order'], [$u1, $a1, $u2]);
        // Shipped: only refund_order is left.
        $this->send(['refund_order'], [$u1, $a1, $u2, $a2, $u3]);

        $tools = array_column($this->inner->requests, 'tools');
        self::assertSame([
            ['name' => 'ship_order', 'defer_loading' => true],
            ['name' => 'refund_order', 'defer_loading' => true],
            ['name' => 'cancel_order'],
        ], $tools[0], 'Tools offered later are deferred, the offered one comes last for the cache mark.');
        self::assertSame([$tools[0], $tools[0], $tools[0]], \array_slice($tools, 1), 'The tools array never changes.');

        self::assertSame([$u1], $this->inner->requests[0]['messages']);
        self::assertSame([$u1, $a1, $u2], $this->inner->requests[1]['messages']);
        $paid = self::change(remove: ['cancel_order'], add: ['ship_order', 'refund_order']);
        self::assertSame([$u1, $a1, $u2, $paid], $this->inner->requests[2]['messages']);
        $shipped = self::change(remove: ['ship_order']);
        self::assertSame([$u1, $a1, $u2, $paid, $a2, $u3, $shipped], $this->inner->requests[3]['messages'], 'Earlier changes stay where they were sent.');

        foreach ($this->inner->requests as $request) {
            self::assertSame([ToolChangesModelClient::BETA], $request['betas']);
            self::assertFalse($request['timeline_left'], 'The timeline option is not sent to the API.');
            self::assertChangesArePlacedAsTheApiRequires($request['messages']);
        }
    }

    public function testWhenNothingIsOfferedAtTheStartAllToolsAreDeclaredAndWithdrawn(): void
    {
        $this->send([], [self::user('u1')]);

        self::assertSame([['name' => 'cancel_order'], ['name' => 'ship_order'], ['name' => 'refund_order']], $this->inner->requests[0]['tools']);
        self::assertSame([self::user('u1'), self::change(remove: self::DECLARED)], $this->inner->requests[0]['messages']);
    }

    public function testRequestsWithoutATimelinePassThroughUnchanged(): void
    {
        $this->client->request(new Model('claude-haiku-4-5'), ['messages' => [self::user('u1')]], ['tools' => [['name' => 'ship_order']]]);

        self::assertSame([['name' => 'ship_order']], $this->inner->requests[0]['tools']);
        self::assertSame([self::user('u1')], $this->inner->requests[0]['messages']);
        self::assertSame([], $this->inner->requests[0]['betas']);
    }

    public function testOnlyModelsThatAcceptToolChangesInMessagesAreSupported(): void
    {
        self::assertTrue(ToolChangesModelClient::supportsModel('claude-haiku-5-5'));
        self::assertTrue(ToolChangesModelClient::supportsModel('claude-opus-5-5'));
        self::assertFalse(ToolChangesModelClient::supportsModel('claude-haiku-4-5'));
        self::assertFalse(ToolChangesModelClient::supportsModel('claude-sonnet-5'));
    }

    /**
     * @param list<string>               $enabled
     * @param list<array<string, mixed>> $messages
     */
    private function send(array $enabled, array $messages): void
    {
        $this->timeline->enable($enabled);
        $this->client->request(new Model('claude-haiku-5-5'), ['messages' => $messages], [
            'tools' => array_map(static fn (string $name): array => ['name' => $name], self::DECLARED),
            ToolTimeline::OPTION => $this->timeline,
        ]);
    }

    /**
     * A system message with tool changes must follow a user message, and be the
     * last message or be followed by an assistant message.
     */
    private static function assertChangesArePlacedAsTheApiRequires(mixed $messages): void
    {
        self::assertIsArray($messages);
        foreach (array_values($messages) as $i => $message) {
            if ('system' !== $message['role']) {
                continue;
            }
            self::assertSame('user', $messages[$i - 1]['role'] ?? null);
            self::assertContains($messages[$i + 1]['role'] ?? 'end', ['assistant', 'end']);
        }
    }

    /**
     * @return array{role: 'user', content: string}
     */
    private static function user(string $text): array
    {
        return ['role' => 'user', 'content' => $text];
    }

    /**
     * @return array{role: 'assistant', content: string}
     */
    private static function assistant(string $text): array
    {
        return ['role' => 'assistant', 'content' => $text];
    }

    /**
     * @param list<string> $remove
     * @param list<string> $add
     *
     * @return array{role: 'system', content: list<array{type: string, tool: array{type: string, name: string}}>}
     */
    private static function change(array $remove = [], array $add = []): array
    {
        $blocks = [];
        foreach ($remove as $name) {
            $blocks[] = ['type' => 'tool_removal', 'tool' => ['type' => 'tool_reference', 'name' => $name]];
        }
        foreach ($add as $name) {
            $blocks[] = ['type' => 'tool_addition', 'tool' => ['type' => 'tool_reference', 'name' => $name]];
        }

        return ['role' => 'system', 'content' => $blocks];
    }
}
