<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support;

use ArrayObject;
use Closure;
use GraphQL\Error\Error;
use GraphQL\Executor\ExecutionContext;
use GraphQL\Executor\ExecutionResult;
use GraphQL\Executor\Executor;
use GraphQL\Executor\ReferenceExecutor;
use GraphQL\Executor\Values;
use GraphQL\Language\AST\DirectiveNode;
use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\AST\FragmentSpreadNode;
use GraphQL\Language\AST\InlineFragmentNode;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\AST\SelectionSetNode;
use GraphQL\Language\Printer;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Schema;
use GraphQL\Utils\AST;
use Rebing\GraphQL\Support\Contracts\OperationDirective;
use RuntimeException;
use SplObjectStorage;
use Throwable;

/**
 * Executes the directives used within an operation.
 *
 * Only used for operations which contain at least one `Directive`.
 *
 * @phpstan-import-type Applied from AppliedDirectives
 */
class DirectiveExecutor extends ReferenceExecutor
{
    /** Limits how often the fields of a fragment are collected per selection set. */
    private const MAX_FRAGMENT_VARIANTS = 10;

    /** Limits the number of directives a field can get from all the surrounding fragments. */
    private const MAX_FRAGMENT_DIRECTIVES = 100;

    /** @var list<DirectiveNode> Directives of the fragments currently being collected, innermost first */
    private array $fragmentDirectives = [];

    /** Identifies `$fragmentDirectives` */
    private string $fragmentKey = '';

    /** @var SplObjectStorage<DirectiveNode,string> */
    private SplObjectStorage $signatures;

    /** @var SplObjectStorage<ArrayObject<int,FieldNode>,SplObjectStorage<FieldNode,list<list<DirectiveNode>>>> */
    private SplObjectStorage $inherited;

    /** @var SplObjectStorage<ArrayObject<int,FieldNode>,Applied> */
    private SplObjectStorage $applied;

    protected function __construct(ExecutionContext $context)
    {
        $this->inherited = new SplObjectStorage;
        $this->applied = new SplObjectStorage;
        $this->signatures = new SplObjectStorage;

        $context->variableValues = self::transformVariables($context->schema, $context->operation, $context->variableValues);

        parent::__construct($context);
    }

    /**
     * @param Closure(): ExecutionResult $execute
     */
    public static function run(string $schemaName, Schema $schema, DocumentNode $document, OperationParams $params, mixed $context, Closure $execute): ExecutionResult
    {
        $factory = Executor::getImplementationFactory();

        try {
            if ([ReferenceExecutor::class, 'create'] === $factory) {
                Executor::setImplementationFactory([static::class, 'create']);
            } elseif (!\is_array($factory) || !is_a($factory[0], self::class, true)) {
                throw new RuntimeException('Directives can not be executed, as the custom GraphQL executor does not extend ' . self::class);
            }

            foreach (self::operationDirectives($schema, $document, $params) as [$directive, $directiveArgs]) {
                if (!$directive instanceof OperationDirective) {
                    continue;
                }

                $next = $execute;
                $execute = static fn (): ExecutionResult => $directive->handleOperation($directiveArgs, $schemaName, $params, $context, $next);
            }

            return $execute();
        } catch (Throwable $exception) {
            return new ExecutionResult(null, [Error::createLocatedError($exception)]);
        } finally {
            Executor::setImplementationFactory($factory);
        }
    }

    /**
     * @return Applied
     */
    private static function operationDirectives(Schema $schema, DocumentNode $document, OperationParams $params): array
    {
        $operation = AST::getOperationAST($document, $params->operation);

        // Avoids coercing the variables twice
        if (!$operation || !self::customDirectives($schema, $operation->directives)) {
            return [];
        }

        [$errors, $variables] = Values::getVariableValues($schema, $operation->variableDefinitions, $params->variables ?? []);

        // The errors are going to be reported by the execution
        return $errors ? [] : self::resolve($schema, $operation->directives, self::transformVariables($schema, $operation, $variables ?? []));
    }

    /**
     * @param array<string,mixed> $variables
     * @return array<string,mixed>
     */
    private static function transformVariables(Schema $schema, OperationDefinitionNode $operation, array $variables): array
    {
        foreach ($operation->variableDefinitions as $definition) {
            $name = $definition->variable->name->value;

            if (\array_key_exists($name, $variables)) {
                $variables[$name] = AppliedDirectives::transformInput($variables[$name], self::resolve($schema, $definition->directives, []));
            }
        }

        return $variables;
    }

    /**
     * Like the original, but keeps track of the directives of fragments.
     */
    protected function collectFields(ObjectType $runtimeType, SelectionSetNode $selectionSet, ArrayObject $fields, ArrayObject $visitedFragmentNames): ArrayObject
    {
        $schema = $this->exeContext->schema;

        foreach ($selectionSet->selections as $selection) {
            /** @var FieldNode|FragmentSpreadNode|InlineFragmentNode $selection */
            if (!$this->shouldIncludeNode($selection)) {
                continue;
            }

            if ($selection instanceof FieldNode) {
                $name = static::getFieldEntryKey($selection);
                $fields[$name] ??= new ArrayObject;
                $this->collectField($fields[$name], $selection);

                continue;
            }

            $directives = self::customDirectives($schema, $selection->directives);

            if ($selection instanceof FragmentSpreadNode) {
                $fragment = $this->exeContext->fragments[$selection->name->value] ?? null;

                if (!$fragment) {
                    continue;
                }

                $directives = [...self::customDirectives($schema, $fragment->directives), ...$directives];
            } else {
                $fragment = $selection;
            }

            if (!$this->doesFragmentConditionMatch($fragment, $runtimeType)) {
                continue;
            }

            $outerDirectives = $this->fragmentDirectives;
            $outerKey = $this->fragmentKey;

            if ($directives) {
                $this->fragmentDirectives = [...$directives, ...$outerDirectives];
                $this->fragmentKey = md5(implode(' ', array_map($this->signature(...), $directives)) . $outerKey);

                if (\count($this->fragmentDirectives) > self::MAX_FRAGMENT_DIRECTIVES) {
                    throw new Error('Too many directives are used by nested fragments.', [$selection]);
                }
            }

            try {
                if ($selection instanceof InlineFragmentNode || $this->visitFragment($selection, $visitedFragmentNames)) {
                    $this->collectFields($runtimeType, $fragment->selectionSet, $fields, $visitedFragmentNames);
                }
            } finally {
                $this->fragmentDirectives = $outerDirectives;
                $this->fragmentKey = $outerKey;
            }
        }

        return $fields;
    }

    /**
     * @param ArrayObject<int,FieldNode> $fieldNodes
     */
    private function collectField(ArrayObject $fieldNodes, FieldNode $node): void
    {
        $this->inherited[$fieldNodes] ??= new SplObjectStorage;
        $inherited = $this->inherited[$fieldNodes];

        if (!isset($inherited[$node])) {
            $fieldNodes[] = $node;
            $inherited[$node] = [];
        }

        // Clients add `__typename` on their own, and rely on its value
        $directives = str_starts_with($node->name->value, '__') ? [] : $this->fragmentDirectives;
        $inherited[$node] = [...$inherited[$node], $directives];
    }

    /**
     * @param ArrayObject<string,mixed> $visited
     * @return bool Whether the fragment has not been visited with the same directives yet
     */
    private function visitFragment(FragmentSpreadNode $spread, ArrayObject $visited): bool
    {
        $name = $spread->name->value;
        $variants = $visited[$name] ?? [];

        if (isset($variants[$this->fragmentKey])) {
            return false;
        }

        if (\count($variants) >= self::MAX_FRAGMENT_VARIANTS) {
            throw new Error("Fragment \"$name\" is used with too many different directives.", [$spread]);
        }

        $visited[$name] = $variants + [$this->fragmentKey => true];

        return true;
    }

    /**
     * Missing types are intended to not depend on the exact version of the parent.
     */
    protected function resolveFieldValueOrError(FieldDefinition $fieldDef, FieldNode $fieldNode, callable $resolveFn, callable $argsMapper, $rootValue, ResolveInfo $info, $contextValue)
    {
        try {
            $resolveFn = AppliedDirectives::wrapResolver($resolveFn, $this->fieldDirectives($info->fieldNodes));
        } catch (Throwable $error) {
            return $error;
        }

        return parent::resolveFieldValueOrError($fieldDef, $fieldNode, $resolveFn, $argsMapper, $rootValue, $info, $contextValue);
    }

    /**
     * The same field may be selected multiple times. A directive applies if it's
     * used by any of the selections, as long as all of them use the same arguments.
     *
     * @param ArrayObject<int,FieldNode> $fieldNodes
     * @return Applied
     */
    private function fieldDirectives(ArrayObject $fieldNodes): array
    {
        if (isset($this->applied[$fieldNodes])) {
            return $this->applied[$fieldNodes];
        }

        $schema = $this->exeContext->schema;
        $nodes = $signatures = [];

        foreach ($fieldNodes as $fieldNode) {
            foreach ($this->inherited[$fieldNodes][$fieldNode] as $inherited) {
                $selected = [];

                foreach ([...self::customDirectives($schema, $fieldNode->directives), ...$inherited] as $node) {
                    $selected[$node->name->value][] = $this->signature($node);

                    if (!isset($signatures[$node->name->value])) {
                        $nodes[] = $node;
                    }
                }

                foreach ($selected as $name => $signature) {
                    if (($signatures[$name] ?? $signature) !== $signature) {
                        throw new Error("Directive \"@$name\" is used with different arguments for the same field.", $fieldNodes);
                    }
                }

                $signatures += $selected;
            }
        }

        return $this->applied[$fieldNodes] = self::resolve($schema, $nodes, $this->exeContext->variableValues);
    }

    /**
     * @param iterable<DirectiveNode> $nodes
     * @return list<DirectiveNode>
     */
    private static function customDirectives(Schema $schema, iterable $nodes): array
    {
        $custom = [];

        foreach ($nodes as $node) {
            if ($schema->getDirective($node->name->value) instanceof Directive) {
                $custom[] = $node;
            }
        }

        return $custom;
    }

    private function signature(DirectiveNode $node): string
    {
        if (isset($this->signatures[$node])) {
            return $this->signatures[$node];
        }

        $args = [];

        foreach ($node->arguments as $argument) {
            $args[] = Printer::doPrint($argument);
        }

        sort($args);

        return $this->signatures[$node] = '@' . $node->name->value . '(' . implode(',', $args) . ')';
    }

    /**
     * @param iterable<DirectiveNode> $nodes
     * @param array<string,mixed> $variables
     * @return Applied
     */
    private static function resolve(Schema $schema, iterable $nodes, array $variables): array
    {
        $applied = [];

        foreach (self::customDirectives($schema, $nodes) as $node) {
            /** @var Directive $directive */
            $directive = $schema->getDirective($node->name->value);
            $applied[] = [$directive, $directive->transformArgs(Values::getArgumentValues($directive, $node, $variables, $schema))];
        }

        return $applied;
    }
}
