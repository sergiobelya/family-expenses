<?php

namespace App\Tests\Architecture;

final class ArchitectureBaseline
{
    private const RULES = [
        'async-dispatch-outside-transaction',
        'application-boundary',
        'context-dependency',
        'domain-collection-property',
        'domain-collection-signature',
        'domain-collection-usage',
        'domain-dependency',
        'presentation-repository',
    ];

    private const DEPTRAC_RULES = [
        'application-boundary',
        'context-dependency',
        'domain-dependency',
        'presentation-repository',
    ];

    /**
     * @param list<array{rule: string, source: string, target: string}> $actual
     * @param list<array<string, string>> $entries
     * @param list<string> $taskIds
     * @param list<array{source: string, target: string}> $deptracDependencies
     * @return list<string>
     */
    public function validate(array $actual, array $entries, array $taskIds, array $deptracDependencies = []): array
    {
        $errors = [];
        $actualKeys = [];
        foreach ($actual as $violation) {
            $actualKeys[self::key($violation)] = true;
        }
        $deptracDependencyKeys = [];
        foreach ($deptracDependencies as $dependency) {
            $deptracDependencyKeys[self::dependencyKey($dependency)] = true;
        }

        $baselineKeys = [];
        $ownedDeptracDependencyKeys = [];
        $previousKey = null;
        foreach ($entries as $index => $entry) {
            $entryNumber = $index + 1;
            $errors = [...$errors, ...$this->validateEntry($entry, $entryNumber, $taskIds)];
            if (!isset($entry['rule'], $entry['source'], $entry['target'], $entry['owner'])) {
                continue;
            }

            $key = self::key($entry);
            if (isset($baselineKeys[$key])) {
                $errors[] = sprintf('Baseline entry %d duplicates an earlier rule/source/target tuple.', $entryNumber);
            }
            $baselineKeys[$key] = true;
            if (in_array($entry['rule'], self::DEPTRAC_RULES, true)
                && isset($deptracDependencyKeys[self::dependencyKey($entry)])
            ) {
                $actualKeys[$key] = true;
                $ownedDeptracDependencyKeys[self::dependencyKey($entry)] = true;
            }
            if ($previousKey !== null && strcmp($previousKey, $key) > 0) {
                $errors[] = sprintf('Baseline entry %d is out of sort order.', $entryNumber);
            }
            $previousKey = $key;
        }

        foreach (array_diff_key($deptracDependencyKeys, $ownedDeptracDependencyKeys) as $key => $_) {
            $errors[] = sprintf(
                'Deptrac skip-baseline dependency has no owner entry: %s',
                str_replace("\0", ' → ', $key),
            );
        }

        foreach (array_diff_key($actualKeys, $baselineKeys) as $key => $_) {
            $errors[] = sprintf('New architecture violation has no baseline entry: %s', str_replace("\0", ' → ', $key));
        }
        foreach (array_diff_key($baselineKeys, $actualKeys) as $key => $_) {
            $errors[] = sprintf('Stale baseline entry no longer occurs: %s', str_replace("\0", ' → ', $key));
        }

        return $errors;
    }

    /** @param array<string, string> $entry
     *  @param list<string> $taskIds
     *  @return list<string>
     */
    private function validateEntry(array $entry, int $entryNumber, array $taskIds): array
    {
        $errors = [];
        $owner = $entry['owner'] ?? '';
        $requiredFields = ['rule', 'source', 'target', 'owner'];
        $expectedFields = $owner === 'deferred'
            ? [...$requiredFields, 'reason', 'revisit']
            : $requiredFields;
        $actualFields = array_keys($entry);
        sort($expectedFields);
        sort($actualFields);
        if ($actualFields !== $expectedFields) {
            $errors[] = sprintf('Baseline entry %d has missing or unexpected fields.', $entryNumber);
        }

        if (!in_array($entry['rule'] ?? null, self::RULES, true)) {
            $errors[] = sprintf('Baseline entry %d has an unknown rule.', $entryNumber);
        }
        foreach (['source', 'target'] as $field) {
            if (!is_string($entry[$field] ?? null) || trim($entry[$field]) === '') {
                $errors[] = sprintf('Baseline entry %d has an empty %s.', $entryNumber, $field);
            } elseif (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)+$/', $entry[$field]) !== 1) {
                $errors[] = sprintf('Baseline entry %d has an invalid %s FQCN.', $entryNumber, $field);
            }
        }

        if ($owner === 'deferred') {
            if (trim($entry['reason'] ?? '') === '') {
                $errors[] = sprintf('Deferred baseline entry %d needs a reason.', $entryNumber);
            }
            $revisit = trim($entry['revisit'] ?? '');
            if ($revisit === '') {
                $errors[] = sprintf('Deferred baseline entry %d needs a revisit value.', $entryNumber);
            } elseif (preg_match('/^AH-\d+[a-z]?$/', $revisit) === 1 && !in_array($revisit, $taskIds, true)) {
                $errors[] = sprintf('Deferred baseline entry %d refers to an unknown revisit task.', $entryNumber);
            } elseif (preg_match('/^AH-\d+[a-z]?$/', $revisit) !== 1 && !str_contains(strtolower($revisit), 'review')) {
                $errors[] = sprintf('Deferred baseline entry %d revisit must name a task or review.', $entryNumber);
            }

            return $errors;
        }

        if (!in_array($owner, $taskIds, true)) {
            $errors[] = sprintf('Baseline entry %d has an invalid or unknown owner.', $entryNumber);
        }
        if (array_key_exists('reason', $entry) || array_key_exists('revisit', $entry)) {
            $errors[] = sprintf('Non-deferred baseline entry %d must not include reason or revisit.', $entryNumber);
        }

        return $errors;
    }

    /** @param array{rule: string, source: string, target: string, ...<string, string>} $entry */
    public static function key(array $entry): string
    {
        return implode("\0", [$entry['rule'], $entry['source'], $entry['target']]);
    }

    /** @param array{source: string, target: string, ...<string, string>} $dependency */
    private static function dependencyKey(array $dependency): string
    {
        return implode("\0", [$dependency['source'], $dependency['target']]);
    }
}
