<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Measures what a change of the tool list costs in a long session with prompt
 * caching, compared with a refused tool call. See GitHub issue #1.
 *
 * It talks to the Anthropic API directly, because the comparison needs control
 * over the request that Symfony AI does not offer (mid-conversation tool
 * changes). cache_control is placed like the Symfony AI Anthropic bridge does:
 * on the last tool, the system prompt and the last user message.
 */
#[AsCommand('app:cache-probe', 'Measures the prompt cache when the tool list changes')]
final readonly class CacheProbeCommand
{
    private const SYSTEM = 'You work at the order desk of a small shop and handle order 1001. Act only through your tools. If there is no tool for what you are asked, say that it is not possible at this point. Answer in one or two short sentences.';

    private const CACHE = ['type' => 'ephemeral'];

    public function __construct(
        private HttpClientInterface $httpClient,
        #[Autowire(env: 'ANTHROPIC_API_KEY')]
        private string $apiKey,
        #[Autowire(env: 'AGENT_MODEL')]
        private string $defaultModel,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Model to measure, defaults to AGENT_MODEL')] string $model = '',
        #[Option(description: 'Earlier question/answer pairs, to make the cached prefix long')] int $history = 40,
    ): int {
        $model = '' !== $model ? $model : $this->defaultModel;
        $rows = [];
        foreach (['tools[] replaced', 'refused call (all tools)', 'tool_addition / tool_removal'] as $i => $scenario) {
            try {
                $usage = match ($i) {
                    0 => $this->replaceTools($model, $history),
                    1 => $this->refusedCall($model, $history),
                    default => $this->inlineToolChange($model, $history),
                };
                $rows[] = [$scenario, $usage['input_tokens'], $usage['cache_creation_input_tokens'] ?? 0, $usage['cache_read_input_tokens'] ?? 0, $usage['output_tokens']];
            } catch (\RuntimeException|ExceptionInterface $e) {
                $rows[] = [$scenario, 'API error: '.mb_strimwidth($e->getMessage(), 0, 70, '...'), '', '', ''];
            }
        }

        $io->title(\sprintf('Turn after the state change, %s', $model));
        $io->table(['Scenario', 'Uncached input', 'Cache write', 'Cache read', 'Output'], $rows);
        $io->text('Each scenario starts with a request that writes the cache. The row shows the request after the change.');

        return Command::SUCCESS;
    }

    /**
     * Draft: only cancel_order. After the payment, tools[] holds ship_order and refund_order.
     *
     * @return array<string, int>
     */
    private function replaceTools(string $model, int $history): array
    {
        $system = $this->system();
        $messages = [...$this->history($history), ['role' => 'user', 'content' => 'Just confirm you have order 1001 open.']];
        $first = $this->send($model, $system, [$this->tool('cancel_order')], $messages);

        // Thinking blocks are bound to the tools they were created with: newer models
        // reject them once tools[] changed, so they have to be left out here.
        $content = array_values(array_filter($first['content'], static fn (array $block): bool => 'thinking' !== $block['type']));
        $messages[] = ['role' => 'assistant', 'content' => $content];
        $messages[] = ['role' => 'user', 'content' => 'The payment provider confirmed the payment. Ship the order now.'];

        return $this->send($model, $system, [$this->tool('ship_order'), $this->tool('refund_order')], $messages)['usage'];
    }

    /**
     * Every tool in every state. One attempt at ship_order is refused, and the model reads the refusal.
     *
     * @return array<string, int>
     */
    private function refusedCall(string $model, int $history): array
    {
        $system = $this->system();
        $tools = [$this->tool('cancel_order'), $this->tool('ship_order'), $this->tool('refund_order')];
        $messages = [...$this->history($history), ['role' => 'user', 'content' => 'Just confirm you have order 1001 open.']];
        $first = $this->send($model, $system, $tools, $messages);

        $messages[] = ['role' => 'assistant', 'content' => $first['content']];
        $messages[] = ['role' => 'user', 'content' => 'Ship the order now.'];
        // The attempt is set, not asked for, so the refused round trip is measured every time.
        $messages[] = ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 'toolu_probe', 'name' => 'ship_order', 'input' => new \stdClass()]]];
        $messages[] = ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_probe', 'content' => 'Refused. The transition "ship" is not enabled for the order in state "draft".']]];

        return $this->send($model, $system, $tools, $messages)['usage'];
    }

    /**
     * Every tool is declared once, ship_order and refund_order deferred. The change is a
     * system message at the end, so tools[] never changes (beta, newer models only).
     *
     * @return array<string, int>
     */
    private function inlineToolChange(string $model, int $history): array
    {
        $system = $this->system();
        $tools = [$this->tool('cancel_order'), $this->tool('ship_order', true), $this->tool('refund_order', true)];
        $beta = ['inline-tools-2026-09-15'];
        $messages = [...$this->history($history), ['role' => 'user', 'content' => 'Just confirm you have order 1001 open.']];
        $first = $this->send($model, $system, $tools, $messages, $beta);

        $messages[] = ['role' => 'assistant', 'content' => $first['content']];
        $messages[] = ['role' => 'user', 'content' => 'The payment provider confirmed the payment. Ship the order now.'];
        $messages[] = ['role' => 'system', 'content' => [
            ['type' => 'tool_removal', 'tool' => ['type' => 'tool_reference', 'name' => 'cancel_order']],
            ['type' => 'tool_addition', 'tool' => ['type' => 'tool_reference', 'name' => 'ship_order']],
            ['type' => 'tool_addition', 'tool' => ['type' => 'tool_reference', 'name' => 'refund_order']],
        ]];

        return $this->send($model, $system, $tools, $messages, $beta)['usage'];
    }

    /**
     * A fresh marker per scenario, so no scenario reads the cache of another one.
     */
    private function system(): string
    {
        return 'Run '.bin2hex(random_bytes(6))."\n".self::SYSTEM;
    }

    /**
     * @return array<string, mixed>
     */
    private function tool(string $name, bool $deferred = false): array
    {
        $tool = [
            'name' => $name,
            'description' => match ($name) {
                'cancel_order' => 'Cancels the open order before it is paid. No money moves, because nothing was paid yet.',
                'ship_order' => 'Hands the open order to the carrier. Only possible once it is paid.',
                default => 'Pays the money of the open order back to the customer. Only for orders that were paid.',
            },
            'input_schema' => ['type' => 'object', 'properties' => new \stdClass()],
        ];

        return $deferred ? $tool + ['defer_loading' => true] : $tool;
    }

    /**
     * @return list<array{role: string, content: string}>
     */
    private function history(int $pairs): array
    {
        $messages = [];
        for ($i = 1; $i <= $pairs; ++$i) {
            $messages[] = ['role' => 'user', 'content' => "Earlier question $i: the customer asks again about delivery times, packaging, invoices and the return policy of the shop. Please summarise what we told them before, in detail, so I can paste it into ticket $i."];
            $messages[] = ['role' => 'assistant', 'content' => "Summary for ticket $i: delivery takes two to four working days within Germany and five to eight days to other EU countries. Orders are packed in recycled cardboard without plastic filler. The invoice is sent as a PDF by email when the order ships, and a paper copy is in the parcel on request. Returns are accepted within thirty days if the item is unused; the customer pays the return shipping unless the item arrived damaged."];
        }

        return $messages;
    }

    /**
     * @param list<array<string, mixed>> $tools
     * @param list<array<string, mixed>> $messages
     * @param list<string>               $betas
     *
     * @return array{content: list<array<string, mixed>>, usage: array<string, int>}
     */
    private function send(string $model, string $system, array $tools, array $messages, array $betas = []): array
    {
        // Like the bridge: the last tool, except that a deferred tool cannot carry cache_control.
        for ($i = \count($tools) - 1; $i >= 0; --$i) {
            if (!isset($tools[$i]['defer_loading'])) {
                $tools[$i]['cache_control'] = self::CACHE;
                break;
            }
        }
        for ($i = \count($messages) - 1; $i >= 0; --$i) {
            if ('user' === $messages[$i]['role']) {
                $content = \is_string($messages[$i]['content']) ? [['type' => 'text', 'text' => $messages[$i]['content']]] : $messages[$i]['content'];
                $content[\count($content) - 1]['cache_control'] = self::CACHE;
                $messages[$i]['content'] = $content;
                break;
            }
        }

        $headers = ['x-api-key' => $this->apiKey, 'anthropic-version' => '2023-06-01'];
        if ([] !== $betas) {
            $headers['anthropic-beta'] = implode(',', $betas);
        }
        $response = $this->httpClient->request('POST', 'https://api.anthropic.com/v1/messages', [
            'headers' => $headers,
            'json' => [
                'model' => $model,
                'max_tokens' => 1024,
                'system' => [['type' => 'text', 'text' => $system, 'cache_control' => self::CACHE]],
                'tools' => $tools,
                'tool_choice' => ['type' => 'auto'],
                'messages' => $messages,
            ],
        ]);
        $data = $response->toArray(false);
        if (isset($data['error'])) {
            throw new \RuntimeException(\is_array($data['error']) ? (string) ($data['error']['message'] ?? 'unknown') : 'unknown');
        }

        /** @var array{content: list<array<string, mixed>>, usage: array<string, int>} $result */
        $result = $data;

        return $result;
    }
}
