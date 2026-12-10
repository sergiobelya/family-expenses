<?php

namespace App\Tests\Architecture;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class PhpClassLoader
{
    /** @return array<string, array{node: ClassLike, imports: array<string, string>}> */
    public function load(string $directory): array
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $nodeFinder = new NodeFinder();
        $classes = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));
        $files = [];
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        foreach ($files as $file) {
            $code = file_get_contents($file);
            if ($code === false) {
                throw new RuntimeException(sprintf('Unable to read PHP file: %s', $file));
            }
            $nodes = $parser->parse($code) ?? [];
            $traverser = new NodeTraverser();
            $traverser->addVisitor(new NameResolver(null, ['replaceNodes' => false]));
            $nodes = $traverser->traverse($nodes);

            foreach ($nodes as $node) {
                if ($node instanceof Namespace_) {
                    $namespace = $node->name?->toString() ?? '';
                    $declarations = $node->stmts;
                } else {
                    $namespace = '';
                    $declarations = [$node];
                }
                $imports = $this->imports($nodeFinder, $declarations);

                foreach ($nodeFinder->find($declarations, static fn(Node $candidate): bool => $candidate instanceof ClassLike && $candidate->name !== null) as $classNode) {
                    if (!$classNode instanceof ClassLike || $classNode->name === null) {
                        continue;
                    }
                    $name = trim($namespace . '\\' . $classNode->name->toString(), '\\');
                    $classes[$name] = ['node' => $classNode, 'imports' => $imports];
                }
            }
        }

        return $classes;
    }

    /**
     * @param array<Node> $nodes
     * @return array<string, string> alias => fully qualified class name
     */
    private function imports(NodeFinder $nodeFinder, array $nodes): array
    {
        $imports = [];
        foreach ($nodeFinder->find($nodes, static fn(Node $node): bool => $node instanceof Use_ || $node instanceof GroupUse) as $statement) {
            if (!$statement instanceof Use_ && !$statement instanceof GroupUse) {
                continue;
            }
            $prefix = $statement instanceof GroupUse ? $statement->prefix->toString() . '\\' : '';
            foreach ($statement->uses as $use) {
                $type = $use->type ?? $statement->type;
                if ($type === Use_::TYPE_FUNCTION || $type === Use_::TYPE_CONSTANT) {
                    continue;
                }

                $target = ltrim($prefix . $use->name->toString(), '\\');
                $separator = strrpos($target, '\\');
                $alias = $use->alias?->toString() ?? ($separator === false ? $target : substr($target, $separator + 1));
                $imports[$alias] = $target;
            }
        }

        return $imports;
    }
}
