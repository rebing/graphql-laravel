<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Unit\DirectiveTests;

use Closure;
use GraphQL\Executor\ExecutionResult;
use GraphQL\Language\DirectiveLocation;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Rebing\GraphQL\Support\Contracts\FieldDirective;
use Rebing\GraphQL\Support\Contracts\OperationDirective;
use Rebing\GraphQL\Support\Directive;
use Rebing\GraphQL\Support\OperationParams;
use RuntimeException;

/**
 * Doesn't call the resolver.
 */
class ReplaceDirective extends Directive implements FieldDirective, OperationDirective
{
    protected $attributes = [
        'name' => 'replace',
    ];

    public function locations(): array
    {
        return [DirectiveLocation::FIELD, DirectiveLocation::QUERY, DirectiveLocation::MUTATION, DirectiveLocation::SUBSCRIPTION];
    }

    public function args(): array
    {
        return [
            'by' => ['type' => Type::nonNull(Type::string())],
        ];
    }

    public function handle(array $directiveArgs, mixed $root, array $args, mixed $context, ResolveInfo $info, Closure $next): mixed
    {
        return $directiveArgs['by'];
    }

    public function handleOperation(array $directiveArgs, string $schemaName, OperationParams $params, mixed $context, Closure $next): ExecutionResult
    {
        throw new RuntimeException($directiveArgs['by']);
    }
}
