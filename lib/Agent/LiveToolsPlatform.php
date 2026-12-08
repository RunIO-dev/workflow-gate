<?php

declare(strict_types=1);

namespace WorkflowGate\Agent;

use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Tool\Tool;

/**
 * Sends the current tools of the toolbox with every model call.
 *
 * An agent reads its toolbox once per call, so a tool that appears while the
 * agent works (the order was just paid, so it can be shipped) would only be
 * offered on the next user message.
 *
 * By default the tools array of each request is the enabled tools. With
 * $declaredTools, every request declares those same tools and a ToolTimeline
 * says which are enabled, for a model client that sends changes as messages
 * (Anthropic\ToolChangesModelClient). Models with preserved thinking need this:
 * they reject earlier thinking once the tools array changed.
 *
 * One instance belongs to one agent run.
 */
final readonly class LiveToolsPlatform implements PlatformInterface
{
    private ToolTimeline $timeline;

    public function __construct(
        private PlatformInterface $platform,
        private ToolboxInterface $toolbox,
        private ?ToolboxInterface $declaredTools = null,
    ) {
        $this->timeline = new ToolTimeline();
    }

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        $enabled = $this->toolbox->getTools();
        $declared = $this->declaredTools?->getTools() ?? [];

        if ([] !== $declared) {
            $this->timeline->enable(array_values(array_map(static fn (Tool $tool): string => $tool->getName(), $enabled)));
            $options['tools'] = $declared;
            $options[ToolTimeline::OPTION] = $this->timeline;
        } elseif ([] !== $enabled) {
            $options['tools'] = $enabled;
        } else {
            unset($options['tools']);
        }

        return $this->platform->invoke($model, $input, $options);
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return $this->platform->getModelCatalog();
    }
}
