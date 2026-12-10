<?php

declare(strict_types=1);

use App\Tests\Architecture\ArchitectureAnalyzer;
use App\Tests\Architecture\ArchitectureBaseline;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

require dirname(__DIR__) . '/vendor/autoload.php';

$projectRoot = dirname(__DIR__);
$analyzer = new ArchitectureAnalyzer();
$violations = $analyzer->analyze($projectRoot . '/src', $projectRoot . '/src');

if (in_array('--discover', $argv, true)) {
    fwrite(STDOUT, json_encode($violations, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL);
    exit(0);
}

$baselinePath = $projectRoot . '/config/architecture/architecture-baseline.json';
$backlogPath = $projectRoot . '/docs/tasks/architecture_hardening_tasks.md';
$deptracBaselinePath = $projectRoot . '/config/architecture/deptrac.baseline.yaml';
$baselineContent = file_get_contents($baselinePath);
$backlogContent = file_get_contents($backlogPath);
$deptracBaselineContent = file_get_contents($deptracBaselinePath);
if ($baselineContent === false || $backlogContent === false || $deptracBaselineContent === false) {
    fwrite(STDERR, "Unable to read an architecture baseline or the task backlog.\n");
    exit(2);
}

try {
    $baseline = json_decode($baselineContent, true, flags: JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    fwrite(STDERR, sprintf("Invalid architecture baseline JSON: %s\n", $exception->getMessage()));
    exit(2);
}

try {
    $deptracBaseline = Yaml::parse($deptracBaselineContent);
} catch (ParseException $exception) {
    fwrite(STDERR, sprintf("Invalid Deptrac baseline YAML: %s\n", $exception->getMessage()));
    exit(2);
}

if (!is_array($deptracBaseline)) {
    fwrite(STDERR, "Deptrac baseline must contain a skip_violations mapping.\n");
    exit(2);
}

$skippedDependencies = $deptracBaseline['deptrac']['skip_violations'] ?? null;
if (!is_array($skippedDependencies)) {
    fwrite(STDERR, "Deptrac baseline must contain a skip_violations mapping.\n");
    exit(2);
}

$deptracDependencies = [];
foreach ($skippedDependencies as $source => $targets) {
    if (!is_string($source) || !is_array($targets)) {
        fwrite(STDERR, "Deptrac baseline contains an invalid dependency entry.\n");
        exit(2);
    }
    foreach ($targets as $target) {
        if (!is_string($target)) {
            fwrite(STDERR, "Deptrac baseline contains an invalid dependency target.\n");
            exit(2);
        }
        $deptracDependencies[] = ['source' => $source, 'target' => $target];
    }
}

if (!is_array($baseline) || !is_array($baseline['entries'] ?? null)) {
    fwrite(STDERR, "Architecture baseline must contain an entries array.\n");
    exit(2);
}

preg_match_all('/\*\*(AH-\d+[a-z]?)\s+—/', $backlogContent, $taskMatches);
$taskIds = array_values(array_unique($taskMatches[1]));
$errors = (new ArchitectureBaseline())->validate($violations, $baseline['entries'], $taskIds, $deptracDependencies);

$entriesByOwner = [];
foreach ($baseline['entries'] as $entry) {
    $entriesByOwner[$entry['owner']][] = $entry;
}
ksort($entriesByOwner);
fwrite(STDOUT, "Open architecture baseline entries:\n");
foreach ($entriesByOwner as $owner => $entries) {
    fwrite(STDOUT, sprintf("- %s: %d\n", $owner, count($entries)));
    foreach ($entries as $entry) {
        $detail = sprintf("  - %s → %s (%s)", $entry['source'], $entry['target'], $entry['rule']);
        if ($owner === 'deferred') {
            $detail .= sprintf(": %s [revisit: %s]", $entry['reason'], $entry['revisit']);
        }
        fwrite(STDOUT, $detail . "\n");
    }
}

if ($errors !== []) {
    foreach ($errors as $error) {
        fwrite(STDERR, sprintf("ERROR: %s\n", $error));
    }
    exit(1);
}

fwrite(STDOUT, sprintf(
    "Architecture checks passed (%d Collection violations; %d baseline entries).\n",
    count($violations),
    count($baseline['entries']),
));
