<?php

declare(strict_types=1);

$finder = new PhpCsFixer\Finder()
    ->in(__DIR__ . '/src')
    ->in(__DIR__ . '/tests');

return new PhpCsFixer\Config()
    ->setRiskyAllowed(false)
    ->setUsingCache(false)
    ->setRules([
        '@PER-CS3x0' => true,
        // Enforces private enum constants; also converts eligible final-class members.
        'protected_to_private' => true,
        // PER-CS 3.1 requires empty closures to use a single-line body.
        'single_line_empty_body' => true,
    ])
    ->setFinder($finder);
