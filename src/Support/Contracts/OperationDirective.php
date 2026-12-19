<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support\Contracts;

use Closure;
use GraphQL\Executor\ExecutionResult;
use Rebing\GraphQL\Support\OperationParams;

/**
 * A directive wrapping the execution of a QUERY, MUTATION or SUBSCRIPTION.
 */
interface OperationDirective
{
    /**
     * Not calling `$next` also skips the authorization, validation and privacy of all fields.
     *
     * @param array<string,mixed> $directiveArgs
     * @param string $schemaName The same operation may give different results for different schemas, e.g. when caching
     * @param Closure(): ExecutionResult $next
     */
    public function handleOperation(array $directiveArgs, string $schemaName, OperationParams $params, mixed $context, Closure $next): ExecutionResult;
}
