<?php

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

final class ArchitectureAnalyzerTest extends TestCase
{
    public function testMappedPrivateDoctrineCollectionPropertiesAreAllowed(): void
    {
        $violations = $this->analyze('Collections/Allowed');

        self::assertSame([], $violations);
    }

    public function testUnmappedDoctrineCollectionPropertiesAreRejected(): void
    {
        $violations = $this->analyze('Collections/Unmapped');

        self::assertSame([
            [
                'rule' => 'domain-collection-property',
                'source' => 'App\\Tests\\Architecture\\Fixtures\\Collections\\Unmapped\\Expense\\Domain\\Entity\\UnmappedCollectionFixture',
                'target' => 'Doctrine\\Common\\Collections\\ArrayCollection',
            ],
            [
                'rule' => 'domain-collection-property',
                'source' => 'App\\Tests\\Architecture\\Fixtures\\Collections\\Unmapped\\Expense\\Domain\\Entity\\UnmappedCollectionFixture',
                'target' => 'Doctrine\\Common\\Collections\\Collection',
            ],
            [
                'rule' => 'domain-collection-usage',
                'source' => 'App\\Tests\\Architecture\\Fixtures\\Collections\\Unmapped\\Expense\\Domain\\Entity\\UnmappedCollectionFixture',
                'target' => 'Doctrine\\Common\\Collections\\ArrayCollection',
            ],
        ], $violations);
    }

    public function testPublicSignaturesAndProtectedPropertiesCannotExposeCollections(): void
    {
        $violations = $this->analyze('Collections/Exposed');

        self::assertSame([
            [
                'rule' => 'domain-collection-property',
                'source' => 'App\\Tests\\Architecture\\Fixtures\\Collections\\Exposed\\Expense\\Domain\\Entity\\ExposedCollectionFixture',
                'target' => 'Doctrine\\Common\\Collections\\ArrayCollection',
            ],
            [
                'rule' => 'domain-collection-property',
                'source' => 'App\\Tests\\Architecture\\Fixtures\\Collections\\Exposed\\Expense\\Domain\\Entity\\ExposedCollectionFixture',
                'target' => 'Doctrine\\Common\\Collections\\Collection',
            ],
            [
                'rule' => 'domain-collection-signature',
                'source' => 'App\\Tests\\Architecture\\Fixtures\\Collections\\Exposed\\Expense\\Domain\\Entity\\ExposedCollectionFixture',
                'target' => 'Doctrine\\Common\\Collections\\ArrayCollection',
            ],
            [
                'rule' => 'domain-collection-signature',
                'source' => 'App\\Tests\\Architecture\\Fixtures\\Collections\\Exposed\\Expense\\Domain\\Entity\\ExposedCollectionFixture',
                'target' => 'Doctrine\\Common\\Collections\\Collection',
            ],
            [
                'rule' => 'domain-collection-usage',
                'source' => 'App\\Tests\\Architecture\\Fixtures\\Collections\\Exposed\\Expense\\Domain\\Entity\\ExposedCollectionFixture',
                'target' => 'Doctrine\\Common\\Collections\\ArrayCollection',
            ],
        ], $violations);
    }

    public function testDependencyRulesAreOwnedByDeptracRatherThanThisAnalyzer(): void
    {
        $violations = $this->analyze('Rules');

        self::assertSame([], $violations);
    }

    /** @return list<array{rule: string, source: string, target: string}> */
    private function analyze(string $fixture): array
    {
        $directory = __DIR__ . '/Fixtures/' . $fixture;

        return (new ArchitectureAnalyzer())->analyze($directory, $directory . '/mapping');
    }
}
