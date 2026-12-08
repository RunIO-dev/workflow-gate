<?php

declare(strict_types=1);

namespace App\Tests\WorkflowGate\Agent\Anthropic;

use App\Tests\WorkflowGate\Parcel;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use WorkflowGate\Agent\Anthropic\PlatformFactory;
use WorkflowGate\Agent\Anthropic\ToolChangesModelClient;
use WorkflowGate\Agent\LiveToolsPlatform;
use WorkflowGate\Agent\ToolTimeline;
use WorkflowGate\Agent\WorkflowToolbox;

/**
 * Goes through the real model client of the Anthropic bridge and checks the HTTP request.
 */
final class PlatformFactoryTest extends TestCase
{
    public function testTheRequestBodyKeepsTheToolsAndCarriesTheChange(): void
    {
        /** @var list<array{body: array<string, mixed>, beta: string}> $sent */
        $sent = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent[] = [
                'body' => json_decode($options['body'], true, flags: \JSON_THROW_ON_ERROR),
                'beta' => $options['normalized_headers']['anthropic-beta'][0] ?? '',
            ];

            return new MockResponse('{"type":"message","role":"assistant","content":[{"type":"text","text":"ok"}],"stop_reason":"end_turn","usage":{"input_tokens":1,"output_tokens":1}}');
        });

        $parcel = new Parcel();
        $platform = new LiveToolsPlatform(
            PlatformFactory::create('key', $http),
            new WorkflowToolbox(Parcel::gate(), $parcel),
            new WorkflowToolbox(Parcel::gate(), $parcel, gated: false),
        );

        $platform->invoke('claude-haiku-5-5', new MessageBag(Message::ofUser('Send it.')))->getResult();
        $parcel->state = 'sent';
        $platform->invoke('claude-haiku-5-5', new MessageBag(Message::ofUser('Send it.'), Message::ofAssistant('Sent.'), Message::ofUser('Deliver it.')))->getResult();

        self::assertCount(2, $sent);
        [$first, $second] = $sent;
        self::assertSame($first['body']['tools'], $second['body']['tools'], 'The tools array never changes.');

        $tools = array_column($second['body']['tools'], null, 'name');
        self::assertTrue($tools['deliver_parcel']['defer_loading']);
        self::assertArrayNotHasKey('cache_control', $tools['deliver_parcel'], 'A deferred tool cannot carry cache_control.');
        self::assertArrayHasKey('cache_control', $tools['send_parcel']);
        self::assertSame('send_parcel', array_key_last($tools), 'The bridge marks the last tool for caching.');

        self::assertSame(['role' => 'system', 'content' => [
            ['type' => 'tool_removal', 'tool' => ['type' => 'tool_reference', 'name' => 'send_parcel']],
            ['type' => 'tool_addition', 'tool' => ['type' => 'tool_reference', 'name' => 'deliver_parcel']],
        ]], $second['body']['messages'][3]);

        foreach ($sent as $request) {
            self::assertStringContainsString(ToolChangesModelClient::BETA, $request['beta']);
            self::assertArrayNotHasKey(ToolTimeline::OPTION, $request['body']);
        }
    }
}
