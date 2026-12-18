<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support\ExecutionMiddleware;

use Closure;
use GraphQL\Executor\ExecutionResult;
use GraphQL\GraphQL as GraphQLBase;
use GraphQL\Language\AST\DirectiveNode;
use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\NodeKind;
use GraphQL\Language\DirectiveLocation;
use GraphQL\Language\Visitor;
use GraphQL\Language\VisitorOperation;
use GraphQL\Type\Schema;
use Illuminate\Contracts\Config\Repository;
use Rebing\GraphQL\Support\Directive;
use Rebing\GraphQL\Support\DirectiveExecutor;
use Rebing\GraphQL\Support\DocumentValidationGate;
use Rebing\GraphQL\Support\OperationParams;

/**
 * This middleware is always added via \Rebing\GraphQL\GraphQL::appendGraphqlExecutionMiddleware
 */
class GraphqlExecutionMiddleware extends AbstractExecutionMiddleware
{
    /** @var Repository */
    private $config;

    public function __construct(Repository $config)
    {
        $this->config = $config;
    }

    public function handle(string $schemaName, Schema $schema, OperationParams $params, $rootValue, $contextValue, Closure $next): ExecutionResult
    {
        $document = $params->getParsedQuery();

        // Validation runs once, here. webonyx is told to skip its internal pass
        // by passing `[]` as the validationRules argument below; see
        // `DocumentValidationGate` for the rationale.
        $validationErrors = DocumentValidationGate::validate(
            $schema,
            $document,
            $params->variables,
        );

        if ([] !== $validationErrors) {
            return new ExecutionResult(null, $validationErrors);
        }

        $defaultFieldResolver = $this->config->get('graphql.defaultFieldResolver');

        $execute = static fn (): ExecutionResult => GraphQLBase::executeQuery(
            $schema,
            $document,
            $rootValue,
            $contextValue,
            $params->variables,
            $params->operation,
            $defaultFieldResolver,
            [], // See above: passing [] skips webonyx's internal validation
        );

        return self::usesDirectives($schema, $document)
            ? DirectiveExecutor::run($schemaName, $schema, $document, $params, $contextValue, $execute)
            : $execute();
    }

    /**
     * Whether the operation uses a custom directive, which requires the `DirectiveExecutor`.
     *
     * Kept here, so the executor is only loaded when needed.
     */
    private static function usesDirectives(Schema $schema, DocumentNode $document): bool
    {
        $names = [];

        foreach ($schema->getDirectives() as $directive) {
            // Directives only usable within the schema can't be part of an operation
            if ($directive instanceof Directive && array_intersect($directive->locations, DirectiveLocation::EXECUTABLE_LOCATIONS)) {
                $names[$directive->name] = true;
            }
        }

        $required = false;

        if ($names) {
            Visitor::visit($document, [
                NodeKind::DIRECTIVE => static function (Node $node) use ($names, &$required): ?VisitorOperation {
                    $required = $node instanceof DirectiveNode && isset($names[$node->name->value]);

                    return $required ? Visitor::stop() : null;
                },
            ]);
        }

        return $required;
    }
}
