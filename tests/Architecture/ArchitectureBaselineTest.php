<?php

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

final class ArchitectureBaselineTest extends TestCase
{
    private const VIOLATION = [
        'rule' => 'domain-collection-usage',
        'source' => 'App\\Expense\\Domain\\Entity\\ExpenseFixture',
        'target' => 'Doctrine\\Common\\Collections\\Collection',
    ];

    public function testAsyncDispatchRuleCanBeOwnedByAh03b(): void
    {
        $violation = [
            'rule' => 'async-dispatch-outside-transaction',
            'source' => 'App\\Presentation\\Fixture\\DirectAsyncDispatchFixture',
            'target' => 'App\\Core\\Application\\Message\\AsyncCommandQueueInterface',
        ];
        $entry = [...$violation, 'owner' => 'AH-03b'];

        self::assertSame([], (new ArchitectureBaseline())->validate([$violation], [$entry], ['AH-03b']));
    }

    public function testUnknownOwnerFailsValidation(): void
    {
        $entries = [[...self::VIOLATION, 'owner' => 'AH-99']];

        $errors = (new ArchitectureBaseline())->validate([self::VIOLATION], $entries, ['AH-10']);

        self::assertContains('Baseline entry 1 has an invalid or unknown owner.', $errors);
    }

    public function testNewAndStaleViolationsFailValidation(): void
    {
        $other = [
            'rule' => 'domain-collection-usage',
            'source' => 'App\\Expense\\Domain\\Entity\\OtherExpenseFixture',
            'target' => 'Doctrine\\Common\\Collections\\ArrayCollection',
        ];
        $entries = [[...self::VIOLATION, 'owner' => 'AH-10']];

        $errors = (new ArchitectureBaseline())->validate([self::VIOLATION, $other], $entries, ['AH-10']);

        self::assertCount(1, $errors);
        self::assertStringContainsString('New architecture violation has no baseline entry:', $errors[0]);

        $stale = [
            'rule' => 'domain-collection-usage',
            'source' => 'App\\Expense\\Domain\\Entity\\ObsoleteExpenseFixture',
            'target' => 'Doctrine\\Common\\Collections\\Collection',
        ];
        $entries[] = [...$stale, 'owner' => 'AH-10'];
        $errors = (new ArchitectureBaseline())->validate([self::VIOLATION], $entries, ['AH-10']);

        self::assertContains(
            'Stale baseline entry no longer occurs: domain-collection-usage → App\\Expense\\Domain\\Entity\\ObsoleteExpenseFixture → Doctrine\\Common\\Collections\\Collection',
            $errors,
        );
    }

    public function testDeptracDependenciesKeepOwnerEntriesCurrent(): void
    {
        $entry = [
            'rule' => 'application-boundary',
            'source' => 'App\\Family\\Application\\Handler',
            'target' => 'App\\Family\\Infrastructure\\Repository',
            'owner' => 'AH-10',
        ];
        $dependency = [
            'source' => $entry['source'],
            'target' => $entry['target'],
        ];

        self::assertSame([], (new ArchitectureBaseline())->validate([], [$entry], ['AH-10'], [$dependency]));
        self::assertContains(
            'Stale baseline entry no longer occurs: application-boundary → App\\Family\\Application\\Handler → App\\Family\\Infrastructure\\Repository',
            (new ArchitectureBaseline())->validate([], [$entry], ['AH-10']),
        );
    }

    public function testUnownedDeptracDependencyFailsValidation(): void
    {
        $dependency = [
            'source' => 'App\\Presentation\\Telegram\\SomeFlow',
            'target' => 'App\\Core\\Infrastructure\\Persistence\\SomeRepository',
        ];

        $errors = (new ArchitectureBaseline())->validate([], [], [], [$dependency]);

        self::assertContains(
            'Deptrac skip-baseline dependency has no owner entry: App\\Presentation\\Telegram\\SomeFlow → App\\Core\\Infrastructure\\Persistence\\SomeRepository',
            $errors,
        );
    }

    public function testDeferredOwnerRequiresReasonAndValidRevisit(): void
    {
        $entry = [
            ...self::VIOLATION,
            'owner' => 'deferred',
            'reason' => 'This legacy coupling is outside the current backlog.',
            'revisit' => 'AH-14 readiness review',
        ];

        self::assertSame([], (new ArchitectureBaseline())->validate([self::VIOLATION], [$entry], ['AH-10', 'AH-14']));

        unset($entry['reason']);
        self::assertNotEmpty((new ArchitectureBaseline())->validate([self::VIOLATION], [$entry], ['AH-10', 'AH-14']));
    }
}
