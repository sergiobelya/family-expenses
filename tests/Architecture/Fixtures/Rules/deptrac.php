<?php

$projectRoot = dirname(__DIR__, 4);
define('DEPTRAC_PATHS', [__DIR__]);
define('DEPTRAC_FIXTURE_NAMESPACE_ROOT', 'App\\Tests\\Architecture\\Fixtures\\Rules');
define('DEPTRAC_BASELINE_PATH', $projectRoot . '/var/cache/deptrac-fixture-baseline.yaml');
define('DEPTRAC_CACHE_PATH', $projectRoot . '/var/cache/deptrac-fixtures.php');

return require $projectRoot . '/config/architecture/deptrac.php';
