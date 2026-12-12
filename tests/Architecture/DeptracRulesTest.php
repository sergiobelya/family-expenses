<?php

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

final class DeptracRulesTest extends TestCase
{
    public function testDeptracRejectsForbiddenDependenciesAndAllowsCurrencyApi(): void
    {
        $projectRoot = dirname(__DIR__, 2);
        $process = proc_open(
            [
                PHP_BINARY,
                $projectRoot . '/vendor/bin/deptrac',
                'analyse',
                '--config-file=' . __DIR__ . '/Fixtures/Rules/deptrac.php',
                '--no-progress',
            ],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $projectRoot,
        );

        self::assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errorOutput = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        self::assertIsString($output);
        self::assertIsString($errorOutput);
        $report = $output . $errorOutput;

        self::assertNotSame(0, $status, $report);
        self::assertStringContainsString(
            'App\\Tests\\Architecture\\Fixtures\\Rules\\Family\\Application\\InfrastructureConsumerFixture must not depend on App\\Tests\\Architecture\\Fixtures\\Rules\\Family\\Infrastructure\\Repository\\FamilyRepository',
            $report,
        );
        self::assertStringContainsString(
            'App\\Tests\\Architecture\\Fixtures\\Rules\\Presentation\\Fixture\\CatalogRepositoryConsumerFixture must not depend on App\\Tests\\Architecture\\Fixtures\\Rules\\Catalog\\Domain\\Repository\\StoreCatalogRepositoryInterface',
            $report,
        );
        self::assertStringContainsString(
            'App\\Tests\\Architecture\\Fixtures\\Rules\\Expense\\Domain\\Entity\\ExpenseCurrencyDomainConsumerFixture must not depend on App\\Currency\\Domain\\ValueObject\\ExchangeRateLookupMissId',
            $report,
        );
        self::assertStringNotContainsString(
            'App\\Tests\\Architecture\\Fixtures\\Rules\\Expense\\Application\\CurrencyApiConsumerFixture must not depend on App\\Currency\\Application\\ReadModel\\ExchangeRateReadModel',
            $report,
        );
        self::assertStringContainsString(
            'App\\Tests\\Architecture\\Fixtures\\Rules\\Currency\\Infrastructure\\Family\\FamilyRateSettingsApiConsumerFixture must not depend on App\\Family\\Domain\\Entity\\Family',
            $report,
        );
        self::assertStringNotContainsString(
            'App\\Tests\\Architecture\\Fixtures\\Rules\\Currency\\Infrastructure\\Family\\FamilyRateSettingsApiConsumerFixture must not depend on App\\Family\\Application\\Api\\GetFamilyRateSettingsQuery',
            $report,
        );
    }
}
