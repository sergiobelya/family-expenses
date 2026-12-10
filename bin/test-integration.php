<?php

declare(strict_types=1);

$databaseUrl = getenv('DATABASE_URL_TEST');
$urlParts = is_string($databaseUrl) ? parse_url($databaseUrl) : false;
$databasePath = is_array($urlParts) ? ($urlParts['path'] ?? null) : null;
$databaseName = is_string($databasePath) ? rawurldecode(ltrim($databasePath, '/')) : '';

if (
    !is_array($urlParts)
    || !in_array($urlParts['scheme'] ?? null, ['postgres', 'postgresql'], true)
    || !isset($urlParts['host'])
    || preg_match('/_test$/D', $databaseName) !== 1
) {
    fwrite(STDERR, 'Integration tests require DATABASE_URL_TEST to target a PostgreSQL database ending exactly in "_test".' . PHP_EOL);
    exit(1);
}

$environment = getenv();
$environment['DATABASE_URL'] = $databaseUrl;
$environment['APP_ENV'] = 'test';

$commands = [
    [PHP_BINARY, 'bin/console', 'doctrine:database:create', '--if-not-exists', '--no-interaction', '--env=test'],
    [PHP_BINARY, 'bin/console', 'doctrine:migrations:migrate', '--no-interaction', '--env=test'],
    [PHP_BINARY, 'bin/console', 'doctrine:schema:validate', '--skip-sync', '--no-interaction', '--env=test'],
    [PHP_BINARY, 'vendor/bin/phpunit', '--configuration=phpunit.integration.xml'],
];

foreach ($commands as $command) {
    $pipes = [];
    $process = proc_open(
        $command,
        [0 => STDIN, 1 => STDOUT, 2 => STDERR],
        $pipes,
        dirname(__DIR__),
        $environment,
    );

    if (!is_resource($process)) {
        fwrite(STDERR, 'Could not start an integration test command.' . PHP_EOL);
        exit(1);
    }

    $exitCode = proc_close($process);
    if ($exitCode !== 0) {
        exit($exitCode);
    }
}
