<?php

declare(strict_types=1);

use Deptrac\Deptrac\Contract\Config\Collector\ClassLikeConfig;
use Deptrac\Deptrac\Contract\Config\DeptracConfig;
use Deptrac\Deptrac\Contract\Config\Layer;
use Deptrac\Deptrac\Contract\Config\Ruleset;

return static function (DeptracConfig $config): void {
    $projectRoot = dirname(__DIR__, 2);
    $contexts = ['Catalog', 'Currency', 'Expense', 'Family', 'Identity', 'Reporting'];
    $fixtureNamespaceRoot = defined('DEPTRAC_FIXTURE_NAMESPACE_ROOT') ? constant('DEPTRAC_FIXTURE_NAMESPACE_ROOT') : null;
    $classLike = static function (string $pattern) use ($fixtureNamespaceRoot): ClassLikeConfig {
        if (!is_string($fixtureNamespaceRoot) || !str_starts_with($pattern, '^App\\')) {
            return ClassLikeConfig::create($pattern);
        }

        $fixturePattern = '^' . $fixtureNamespaceRoot . '\\' . substr($pattern, strlen('^App\\'));

        return ClassLikeConfig::create(sprintf('(?:%s|%s)', $pattern, $fixturePattern));
    };

    $coreDomain = Layer::withName('CoreDomain')->collectors(
        $classLike('^App\\Core\\Domain\\'),
    );
    $coreApplication = Layer::withName('CoreApplication')->collectors(
        $classLike('^App\\Core\\Application\\'),
    );
    $coreInfrastructure = Layer::withName('CoreInfrastructure')->collectors(
        $classLike('^App\\Core\\Infrastructure\\'),
    );
    $currencyApi = Layer::withName('CurrencyApplicationApi')->collectors(
        $classLike('^App\\Currency\\Application\\Api\\'),
    );
    $familyApi = Layer::withName('FamilyApplicationApi')->collectors(
        $classLike('^App\\Family\\Application\\Api\\'),
    );
    $domainExternalAllowlist = Layer::withName('DomainExternalAllowlist')->collectors(
        ClassLikeConfig::create('^(?:Doctrine\\Common\\Collections\\(?:Collection|ArrayCollection)|Symfony\\Component\\Uid\\)'),
    );
    $phpRuntime = Layer::withName('PhpRuntime')->collectors(
        ClassLikeConfig::create('^[A-Za-z_][A-Za-z0-9_]*$'),
    );
    $external = Layer::withName('External')->collectors(
        ClassLikeConfig::create('^(?!App\\)(?!Doctrine\\Common\\Collections\\(?:Collection|ArrayCollection)$)(?!Symfony\\Component\\Uid\\)(?=.*\\).+'),
    );
    $presentation = Layer::withName('Presentation')->collectors(
        $classLike('^App\\Presentation\\'),
    );

    $contextLayers = [];
    $layers = [
        $coreDomain,
        $coreApplication,
        $coreInfrastructure,
        $currencyApi,
        $familyApi,
        $domainExternalAllowlist,
        $phpRuntime,
        $external,
        $presentation,
    ];
    foreach ($contexts as $context) {
        $applicationPattern = '^App\\' . $context . '\\Application\\';
        if ($context === 'Currency') {
            $applicationPattern = '^App\\Currency\\Application\\(?!Api\\)';
        } elseif ($context === 'Family') {
            $applicationPattern = '^App\\Family\\Application\\(?!Api\\)';
        }
        $contextLayers[$context] = [
            'domain' => Layer::withName($context . 'Domain')->collectors(
                $classLike('^App\\' . $context . '\\Domain\\(?!Repository\\)'),
            ),
            'repository' => Layer::withName($context . 'DomainRepositories')->collectors(
                $classLike('^App\\' . $context . '\\Domain\\Repository\\'),
            ),
            'application' => Layer::withName($context . 'Application')->collectors(
                $classLike($applicationPattern),
            ),
            'infrastructure' => Layer::withName($context . 'Infrastructure')->collectors(
                $classLike('^App\\' . $context . '\\Infrastructure\\'),
            ),
        ];
        array_push($layers, ...array_values($contextLayers[$context]));
    }

    $rulesets = [
        Ruleset::forLayer($coreDomain)->accesses($coreDomain, $domainExternalAllowlist, $phpRuntime),
        Ruleset::forLayer($coreApplication)->accesses(
            $coreApplication,
            $coreDomain,
            $domainExternalAllowlist,
            $phpRuntime,
            $external,
        ),
        Ruleset::forLayer($coreInfrastructure)->accesses(
            $coreInfrastructure,
            $coreApplication,
            $coreDomain,
            $domainExternalAllowlist,
            $phpRuntime,
            $external,
        ),
        Ruleset::forLayer($currencyApi)->accesses(
            $currencyApi,
            $contextLayers['Currency']['application'],
            $contextLayers['Currency']['domain'],
            $coreApplication,
            $coreDomain,
            $domainExternalAllowlist,
            $phpRuntime,
            $external,
        ),
        Ruleset::forLayer($familyApi)->accesses(
            $familyApi,
            $coreDomain,
            $phpRuntime,
        ),
    ];

    foreach ($contexts as $context) {
        $domain = $contextLayers[$context]['domain'];
        $repository = $contextLayers[$context]['repository'];
        $application = $contextLayers[$context]['application'];
        $infrastructure = $contextLayers[$context]['infrastructure'];

        $rulesets[] = Ruleset::forLayer($domain)->accesses(
            $domain,
            $coreDomain,
            $domainExternalAllowlist,
            $phpRuntime,
        );
        $rulesets[] = Ruleset::forLayer($repository)->accesses(
            $repository,
            $domain,
            $coreDomain,
            $domainExternalAllowlist,
            $phpRuntime,
            $external,
        );

        $applicationAccess = [
            $application,
            $repository,
            $domain,
            $coreApplication,
            $coreDomain,
            $domainExternalAllowlist,
            $phpRuntime,
            $external,
        ];
        if (in_array($context, ['Expense', 'Reporting'], true)) {
            $applicationAccess[] = $currencyApi;
        }
        if ($context === 'Family') {
            $applicationAccess[] = $familyApi;
        }
        $rulesets[] = Ruleset::forLayer($application)->accesses(...$applicationAccess);

        $infrastructureAccess = [
            $infrastructure,
            $application,
            $repository,
            $domain,
            $coreInfrastructure,
            $coreApplication,
            $coreDomain,
            $domainExternalAllowlist,
            $phpRuntime,
            $external,
        ];
        if ($context === 'Family') {
            $infrastructureAccess[] = $familyApi;
        }
        if ($context === 'Currency') {
            $infrastructureAccess[] = $familyApi;
            $infrastructureAccess[] = $currencyApi;
        }
        if (in_array($context, ['Expense', 'Reporting'], true)) {
            $infrastructureAccess[] = $currencyApi;
        }
        if ($context === 'Expense') {
            $infrastructureAccess[] = $familyApi;
        }
        if ($context === 'Reporting') {
            $infrastructureAccess[] = $familyApi;
        }
        $rulesets[] = Ruleset::forLayer($infrastructure)->accesses(...$infrastructureAccess);
    }

    $presentationAccess = [
        $presentation,
        $coreApplication,
        $coreDomain,
        $currencyApi,
        $familyApi,
        $domainExternalAllowlist,
        $phpRuntime,
        $external,
    ];
    foreach ($contexts as $context) {
        array_push(
            $presentationAccess,
            $contextLayers[$context]['application'],
            $contextLayers[$context]['domain'],
        );
    }
    $rulesets[] = Ruleset::forLayer($presentation)->accesses(...$presentationAccess);

    $paths = defined('DEPTRAC_PATHS') ? constant('DEPTRAC_PATHS') : [$projectRoot . '/src'];
    $cachePath = defined('DEPTRAC_CACHE_PATH') ? constant('DEPTRAC_CACHE_PATH') : $projectRoot . '/var/cache/deptrac.php';
    $config
        ->paths(...$paths)
        ->layers(...$layers)
        ->rulesets(...$rulesets)
        ->cacheFile($cachePath);

    $baselinePath = defined('DEPTRAC_BASELINE_PATH') ? constant('DEPTRAC_BASELINE_PATH') : __DIR__ . '/deptrac.baseline.yaml';
    if (is_string($baselinePath) && is_file($baselinePath)) {
        $config->baseline($baselinePath);
    }
};
