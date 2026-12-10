<?php

namespace App\Tests\Architecture;

use DOMDocument;
use DOMElement;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class DoctrineMappingPropertyReader
{
    /** @return array<string, array<string, true>> */
    public function read(string $directory): array
    {
        $mapped = [];
        if (!is_dir($directory)) {
            return $mapped;
        }

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'xml') {
                continue;
            }

            $document = new DOMDocument();
            if (!$document->load($file->getPathname(), LIBXML_NONET | LIBXML_NOBLANKS)) {
                throw new RuntimeException(sprintf('Unable to parse Doctrine mapping: %s', $file->getPathname()));
            }
            foreach ($document->getElementsByTagNameNS('*', 'entity') as $entity) {
                $class = $entity->getAttribute('name');
                foreach ($entity->childNodes as $mapping) {
                    if ($mapping instanceof DOMElement && $mapping->hasAttribute('field')) {
                        $mapped[strtolower($class)][$mapping->getAttribute('field')] = true;
                    }
                }
            }
        }

        return $mapped;
    }
}
