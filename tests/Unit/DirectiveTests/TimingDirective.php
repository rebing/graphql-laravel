<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Unit\DirectiveTests;

use Closure;
use GraphQL\Executor\ExecutionResult;
use GraphQL\Language\DirectiveLocation;
use Rebing\GraphQL\Support\Contracts\OperationDirective;
use Rebing\GraphQL\Support\Directive;
use Rebing\GraphQL\Support\OperationParams;

/**
 * Example of an `OperationDirective`: wraps the execution of a whole operation.
 */
class TimingDirective extends Directive implements OperationDirective
{
    protected $attributes = [
        'name' => 'timing',
        'description' => 'Adds the duration of the execution to the extensions of the response.',
        // Directives can be used on directives as well
        'directives' => [
            [SinceDirective::class, ['version' => '1.2']],
        ],
    ];

    public function locations(): array
    {
        return [
            DirectiveLocation::QUERY,
            DirectiveLocation::MUTATION,
            DirectiveLocation::SUBSCRIPTION,
        ];
    }

    public function handleOperation(array $directiveArgs, string $schemaName, OperationParams $params, mixed $context, Closure $next): ExecutionResult
    {
        $start = microtime(true);
        $result = $next();
        $result->extensions['durationMs'] = (microtime(true) - $start) * 1000;

        return $result;
    }
}
