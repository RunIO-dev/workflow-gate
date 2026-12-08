<?php

declare(strict_types=1);

namespace App\Tests\WorkflowGate\Agent;

use PHPUnit\Framework\TestCase;
use WorkflowGate\Agent\ToolTimeline;

final class ToolTimelineTest extends TestCase
{
    private const DECLARED = ['cancel_order', 'ship_order', 'refund_order'];

    public function testTheFirstRequestFixesTheInitialOffer(): void
    {
        $timeline = $this->record(['cancel_order'], 1);

        self::assertSame(['cancel_order'], $timeline->initial());
        self::assertSame([], $timeline->changes());
    }

    public function testAToolCanBeWithdrawnAndOfferedAgain(): void
    {
        $timeline = $this->record(['cancel_order'], 1);
        $this->record([], 3, $timeline);
        $this->record(['cancel_order'], 5, $timeline);

        self::assertSame([
            ['position' => 3, 'add' => [], 'remove' => ['cancel_order']],
            ['position' => 5, 'add' => ['cancel_order'], 'remove' => []],
        ], $timeline->changes());
    }

    public function testARetryAtTheSamePositionThatChangesNothingRemovesTheChange(): void
    {
        $timeline = $this->record(['cancel_order'], 1);
        $this->record(['ship_order'], 3, $timeline);
        $this->record(['cancel_order'], 3, $timeline);

        self::assertSame([], $timeline->changes());
    }

    public function testToolsThatAreNotDeclaredAreNotOffered(): void
    {
        $timeline = $this->record(['cancel_order', 'unknown_tool'], 1);
        $this->record(['unknown_tool'], 3, $timeline);

        self::assertSame(['cancel_order'], $timeline->initial());
        self::assertSame([['position' => 3, 'add' => [], 'remove' => ['cancel_order']]], $timeline->changes());
    }

    public function testWhenNoDeclaredToolIsOfferedAtTheStartAllAreDeclaredAndWithdrawn(): void
    {
        $timeline = $this->record(['unknown_tool'], 1);

        self::assertSame(self::DECLARED, $timeline->initial());
        self::assertSame([['position' => 1, 'add' => [], 'remove' => self::DECLARED]], $timeline->changes());
    }

    public function testARequestCannotGoBackBeforeTheLastChange(): void
    {
        $timeline = $this->record(['cancel_order'], 1);
        $this->record(['ship_order'], 5, $timeline);

        $this->expectException(\LogicException::class);
        $this->record(['refund_order'], 3, $timeline);
    }

    /**
     * @param list<string> $enabled
     */
    private function record(array $enabled, int $position, ToolTimeline $timeline = new ToolTimeline()): ToolTimeline
    {
        $timeline->enable($enabled);
        $timeline->record($position, self::DECLARED);

        return $timeline;
    }
}
