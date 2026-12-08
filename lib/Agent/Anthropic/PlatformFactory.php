<?php

declare(strict_types=1);

namespace WorkflowGate\Agent\Anthropic;

use Symfony\AI\Platform\Bridge\Anthropic\Contract\AnthropicContract;
use Symfony\AI\Platform\Bridge\Anthropic\ModelCatalog;
use Symfony\AI\Platform\Bridge\Anthropic\ModelClient;
use Symfony\AI\Platform\Bridge\Anthropic\ResultConverter;
use Symfony\AI\Platform\Contract;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\Provider;
use Symfony\Component\HttpClient\EventSourceHttpClient;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The Anthropic platform of Symfony AI, with ToolChangesModelClient around its
 * model client. Built like Symfony\AI\Platform\Bridge\Anthropic\Factory, which
 * offers no way to wrap the model client.
 */
final class PlatformFactory
{
    /**
     * @param 'none'|'short'|'long' $cacheRetention
     */
    public static function create(
        #[\SensitiveParameter] string $apiKey,
        ?HttpClientInterface $httpClient = null,
        ModelCatalogInterface $modelCatalog = new ModelCatalog(),
        ?Contract $contract = null,
        ?EventDispatcherInterface $eventDispatcher = null,
        string $cacheRetention = 'short',
    ): Platform {
        $httpClient = $httpClient instanceof EventSourceHttpClient ? $httpClient : new EventSourceHttpClient($httpClient);

        return new Platform([new Provider(
            'anthropic',
            [new ToolChangesModelClient(new ModelClient($httpClient, $apiKey, $cacheRetention))],
            [new ResultConverter()],
            $modelCatalog,
            $contract ?? AnthropicContract::create(),
            $eventDispatcher,
        )], eventDispatcher: $eventDispatcher);
    }
}
