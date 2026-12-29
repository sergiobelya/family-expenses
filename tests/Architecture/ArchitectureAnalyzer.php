<?php

namespace App\Tests\Architecture;

use PhpParser\Node;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Property;
use PhpParser\NodeFinder;

final class ArchitectureAnalyzer
{
    private const DOCTRINE_COLLECTIONS = [
        'Doctrine\\Common\\Collections\\Collection',
        'Doctrine\\Common\\Collections\\ArrayCollection',
    ];

    private const APPROVED_APPLICATION_ASYNC_QUEUE_SERVICES = [
        'App\\Currency\\Application\\RateResolution\\ExchangeRateResolutionService' => true,
        'App\\Reporting\\Application\\Service\\ExpenseReportExportService' => true,
        'App\\Reporting\\Application\\Service\\ExpenseReportGenerationService' => true,
    ];

    private const ASYNC_QUEUE_SERVICE_METHODS = [
        'App\\Currency\\Application\\RateResolution\\ExchangeRateResolutionRequestInterface' => ['request'],
        'App\\Currency\\Application\\RateResolution\\ExchangeRateResolutionService' => ['request'],
        'App\\Reporting\\Application\\Api\\ExpenseReportExportServiceInterface' => ['request'],
        'App\\Reporting\\Application\\Api\\ExpenseReportGenerationServiceInterface' => ['generate'],
        'App\\Reporting\\Application\\Service\\ExpenseReportExportService' => ['request'],
        'App\\Reporting\\Application\\Service\\ExpenseReportGenerationService' => ['generate'],
    ];

    /** @var array<string, array{node: ClassLike, imports: array<string, string>}> */
    private array $classes = [];

    /** @var array<string, array<string, true>> */
    private array $mappedProperties = [];

    private NodeFinder $nodeFinder;

    /** @return list<array{rule: string, source: string, target: string}> */
    public function analyze(string $sourceDirectory, string $mappingDirectory): array
    {
        $this->nodeFinder = new NodeFinder();
        $this->mappedProperties = (new DoctrineMappingPropertyReader())->read($mappingDirectory);
        $this->classes = (new PhpClassLoader())->load($sourceDirectory);

        $violations = [];
        foreach ($this->classes as $source => $class) {
            $this->checkDomainCollections($source, $class, $violations);
            $this->checkAsyncDispatchBoundaries($source, $class, $violations);
        }

        $uniqueViolations = [];
        foreach ($violations as $violation) {
            $uniqueViolations[implode("\0", $violation)] = $violation;
        }
        $violations = array_values($uniqueViolations);
        usort($violations, self::compareEntries(...));

        return $violations;
    }

    /**
     * @param array{node: ClassLike, imports: array<string, string>} $class
     * @param list<array{rule: string, source: string, target: string}> $violations
     */
    private function checkDomainCollections(string $source, array $class, array &$violations): void
    {
        [$context, $layer] = self::contextAndLayer($source);
        if ($context === null || $layer !== 'Domain') {
            return;
        }

        $classNode = $class['node'];
        /** @var array<string, array{mappedPrivate: bool, hasCollectionType: bool}> $properties */
        $properties = [];
        foreach ($classNode->stmts ?? [] as $statement) {
            if (!$statement instanceof Property) {
                continue;
            }

            foreach ($statement->props as $property) {
                $name = $property->name->toString();
                $hasCollectionType = $this->collectionTargetsIn($statement->type) !== []
                    || $this->docCollectionTargets($statement->getDocComment()?->getText(), $class['imports']) !== [];
                $mappedPrivate = $statement->isPrivate()
                    && $this->isEntityOrAggregate($source)
                    && isset($this->mappedProperties[strtolower($source)][$name]);
                $properties[$name] = ['mappedPrivate' => $mappedPrivate, 'hasCollectionType' => $hasCollectionType];

                if ($hasCollectionType && !$mappedPrivate) {
                    foreach (array_unique([
                        ...$this->collectionTargetsIn($statement->type),
                        ...$this->docCollectionTargets($statement->getDocComment()?->getText(), $class['imports']),
                    ]) as $target) {
                        $this->addViolation('domain-collection-property', $source, $target, $violations);
                    }
                }
            }
        }

        foreach ($classNode->stmts ?? [] as $statement) {
            if (!$statement instanceof ClassMethod) {
                continue;
            }

            $signatureTargets = [];
            foreach ($statement->getParams() as $parameter) {
                $signatureTargets = [...$signatureTargets, ...$this->collectionTargetsIn($parameter->type)];
            }
            $signatureTargets = [...$signatureTargets, ...$this->collectionTargetsIn($statement->returnType)];
            $signatureTargets = [...$signatureTargets, ...$this->docCollectionTargets($statement->getDocComment()?->getText(), $class['imports'])];
            if ($signatureTargets !== []) {
                $rule = $this->isPublicOrProtected($statement) ? 'domain-collection-signature' : 'domain-collection-usage';
                foreach (array_unique($signatureTargets) as $target) {
                    $this->addViolation($rule, $source, $target, $violations);
                }
            }
        }

        $this->walk($classNode, [], function (Node $node, array $ancestors) use ($source, $class, $properties, &$violations): void {
            if (!$node instanceof Property && !$node instanceof ClassMethod) {
                foreach ($this->docCollectionTargets($node->getDocComment()?->getText(), $class['imports']) as $target) {
                    $this->addViolation('domain-collection-usage', $source, $target, $violations);
                }
            }

            if (!$node instanceof Name) {
                return;
            }

            $target = self::resolvedName($node);
            if (!self::isDoctrineCollection($target)) {
                return;
            }

            foreach ($ancestors as $ancestor) {
                if ($ancestor instanceof Property && $ancestor->type !== null && $this->containsNode($ancestor->type, $node)) {
                    return;
                }
                if ($ancestor instanceof ClassMethod && $this->isInMethodSignature($ancestor, $node)) {
                    return;
                }
            }

            $newExpression = null;
            foreach (array_reverse($ancestors) as $ancestor) {
                if ($ancestor instanceof New_ && $this->containsNode($ancestor->class, $node)) {
                    $newExpression = $ancestor;
                    break;
                }
            }
            if ($newExpression !== null && $newExpression->class instanceof Name
                && self::isArrayCollection(self::resolvedName($newExpression->class))
            ) {
                $assignment = null;
                foreach (array_reverse($ancestors) as $ancestor) {
                    if ($ancestor instanceof Assign && $this->containsNode($ancestor->expr, $newExpression)) {
                        $assignment = $ancestor;
                        break;
                    }
                }
                $propertyName = $this->assignedThisProperty($assignment);
                if ($propertyName !== null && ($properties[$propertyName]['mappedPrivate'] ?? false)
                    && $properties[$propertyName]['hasCollectionType']
                ) {
                    return;
                }
            }

            $this->addViolation('domain-collection-usage', $source, $target, $violations);
        });
    }

    /**
     * @param array{node: ClassLike, imports: array<string, string>} $class
     * @param list<array{rule: string, source: string, target: string}> $violations
     */
    private function checkAsyncDispatchBoundaries(string $source, array $class, array &$violations): void
    {
        $queue = 'App\\Core\\Application\\Message\\AsyncCommandQueueInterface';
        $isPresentation = str_starts_with($source, 'App\\Presentation\\');
        $isHandler = str_ends_with($source, 'Handler') || $this->hasMessageHandlerAttribute($class['node']);
        $isTransactionalHandler = $this->isTransactionalMessageHandler($class['node']);
        if ($this->usesAsyncQueueServiceApi($class['node']) && !$isTransactionalHandler) {
            $this->addViolation('async-dispatch-outside-transaction', $source, $queue, $violations);
        }

        $usesQueue = $this->nodeFinder->findFirst(
            $class['node'],
            static fn(Node $node): bool => $node instanceof Name && self::resolvedName($node) === $queue,
        ) !== null;
        if (!$usesQueue) {
            return;
        }

        $isUnapprovedApplicationService = str_contains($source, '\\Application\\')
            && !$isHandler
            && !isset(self::APPROVED_APPLICATION_ASYNC_QUEUE_SERVICES[$source]);
        if ($isPresentation || ($isHandler && !$isTransactionalHandler) || $isUnapprovedApplicationService) {
            $this->addViolation('async-dispatch-outside-transaction', $source, $queue, $violations);
        }
    }

    private function usesAsyncQueueServiceApi(ClassLike $class): bool
    {
        /** @var array<string, list<string>> $propertyTypes */
        $propertyTypes = [];
        foreach ($class->stmts ?? [] as $statement) {
            if ($statement instanceof Property) {
                foreach ($statement->props as $property) {
                    $propertyTypes[$property->name->toString()] = $this->typeNames($statement->type);
                }
            }
            if (!$statement instanceof ClassMethod || $statement->name->toString() !== '__construct') {
                continue;
            }
            foreach ($statement->getParams() as $parameter) {
                if ($parameter->flags === 0 || !$parameter->var instanceof Variable || !is_string($parameter->var->name)) {
                    continue;
                }
                $propertyTypes[$parameter->var->name] = $this->typeNames($parameter->type);
            }
        }

        foreach ($this->nodeFinder->find($class, static fn(Node $node): bool => $node instanceof MethodCall) as $call) {
            if (
                !$call instanceof MethodCall
                || !$call->var instanceof PropertyFetch
                || !$call->var->var instanceof Variable
                || $call->var->var->name !== 'this'
                || !$call->var->name instanceof Identifier
                || !$call->name instanceof Identifier
            ) {
                continue;
            }
            $methods = $call->name->toString();
            foreach ($propertyTypes[$call->var->name->toString()] ?? [] as $propertyType) {
                if (in_array($methods, self::ASYNC_QUEUE_SERVICE_METHODS[$propertyType] ?? [], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<string> */
    private function typeNames(?Node $type): array
    {
        if ($type === null) {
            return [];
        }

        $names = [];
        foreach ($this->nodeFinder->find($type, static fn(Node $node): bool => $node instanceof Name) as $name) {
            if ($name instanceof Name) {
                $names[] = self::resolvedName($name);
            }
        }

        return array_values(array_unique($names));
    }

    private function hasMessageHandlerAttribute(ClassLike $class): bool
    {
        foreach ($class->attrGroups as $attributeGroup) {
            foreach ($attributeGroup->attrs as $attribute) {
                if (self::resolvedName($attribute->name) === 'Symfony\\Component\\Messenger\\Attribute\\AsMessageHandler') {
                    return true;
                }
            }
        }

        return false;
    }

    private function isTransactionalMessageHandler(ClassLike $class): bool
    {
        foreach ($class->attrGroups as $attributeGroup) {
            foreach ($attributeGroup->attrs as $attribute) {
                if (self::resolvedName($attribute->name) !== 'Symfony\\Component\\Messenger\\Attribute\\AsMessageHandler') {
                    continue;
                }

                foreach ($attribute->args as $argument) {
                    if (
                        $argument->name?->toString() === 'bus'
                        && $argument->value instanceof \PhpParser\Node\Scalar\String_
                        && $argument->value->value === 'command.bus'
                    ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }


    /** @return list<string> */
    private function collectionTargetsIn(?Node $node): array
    {
        if ($node === null) {
            return [];
        }

        $targets = [];
        foreach ($this->nodeFinder->find($node, static fn(Node $candidate): bool => $candidate instanceof Name) as $name) {
            if (!$name instanceof Name) {
                continue;
            }
            $target = self::resolvedName($name);
            if (self::isDoctrineCollection($target)) {
                $targets[] = $target;
            }
        }

        return array_values(array_unique($targets));
    }

    /** @param array<string, string> $imports
     *  @return list<string>
     */
    private function docCollectionTargets(?string $comment, array $imports): array
    {
        if ($comment === null) {
            return [];
        }

        $targets = [];
        foreach ($imports as $alias => $target) {
            if (!self::isDoctrineCollection($target)) {
                continue;
            }
            if (preg_match('/(?<![A-Za-z0-9_])' . preg_quote($alias, '/') . '(?![A-Za-z0-9_])/', $comment) === 1) {
                $targets[] = $target;
            }
        }
        foreach (self::DOCTRINE_COLLECTIONS as $target) {
            if (preg_match('/(?<![A-Za-z0-9_])\\?' . preg_quote($target, '/') . '(?![A-Za-z0-9_])/', $comment) === 1) {
                $targets[] = $target;
            }
        }

        return array_values(array_unique($targets));
    }

    private function isPublicOrProtected(ClassMethod $method): bool
    {
        return !$method->isPrivate();
    }

    private function isInMethodSignature(ClassMethod $method, Node $node): bool
    {
        foreach ($method->getParams() as $parameter) {
            if ($parameter->type !== null && $this->containsNode($parameter->type, $node)) {
                return true;
            }
        }

        return $method->returnType !== null && $this->containsNode($method->returnType, $node);
    }

    private function isEntityOrAggregate(string $class): bool
    {
        return str_contains($class, '\\Domain\\Entity\\') || str_contains($class, '\\Domain\\Aggregate\\');
    }

    private function assignedThisProperty(?Assign $assignment): ?string
    {
        $variable = $assignment?->var;
        if (!$variable instanceof PropertyFetch
            || !$variable->var instanceof Variable
            || $variable->var->name !== 'this'
            || !$variable->name instanceof Identifier
        ) {
            return null;
        }

        return $variable->name->toString();
    }

    private function containsNode(Node $root, Node $candidate): bool
    {
        return $root === $candidate || $this->nodeFinder->findFirst($root, static fn(Node $node): bool => $node === $candidate) !== null;
    }

    /** @param list<Node> $ancestors */
    private function walk(Node $node, array $ancestors, callable $visitor): void
    {
        $visitor($node, $ancestors);
        $ancestors[] = $node;
        foreach ($node->getSubNodeNames() as $subNodeName) {
            $child = $node->{$subNodeName};
            if ($child instanceof Node) {
                $this->walk($child, $ancestors, $visitor);
            } elseif (is_array($child)) {
                foreach ($child as $item) {
                    if ($item instanceof Node) {
                        $this->walk($item, $ancestors, $visitor);
                    }
                }
            }
        }
    }

    /** @param list<array{rule: string, source: string, target: string}> $violations */
    private function addViolation(string $rule, string $source, string $target, array &$violations): void
    {
        $violations[] = ['rule' => $rule, 'source' => $source, 'target' => $target];
    }

    /** @return array{?string, ?string} */
    private static function contextAndLayer(string $class): array
    {
        $parts = explode('\\', $class);
        if (array_slice($parts, 0, 5) === ['App', 'Tests', 'Architecture', 'Fixtures', 'Collections']) {
            return [$parts[6] ?? null, $parts[7] ?? null];
        }
        if ($parts[0] !== 'App' || !isset($parts[1])) {
            return [null, null];
        }

        return [$parts[1], $parts[2] ?? null];
    }

    private static function resolvedName(Name $name): string
    {
        $resolvedName = $name->getAttribute('resolvedName');

        return $resolvedName instanceof Name ? $resolvedName->toString() : $name->toString();
    }

    private static function isDoctrineCollection(string $class): bool
    {
        return in_array($class, self::DOCTRINE_COLLECTIONS, true);
    }

    private static function isArrayCollection(string $class): bool
    {
        return $class === 'Doctrine\\Common\\Collections\\ArrayCollection';
    }


    /** @param array{rule: string, source: string, target: string} $left
     *  @param array{rule: string, source: string, target: string} $right
     */
    private static function compareEntries(array $left, array $right): int
    {
        return [$left['rule'], $left['source'], $left['target']] <=> [$right['rule'], $right['source'], $right['target']];
    }
}
