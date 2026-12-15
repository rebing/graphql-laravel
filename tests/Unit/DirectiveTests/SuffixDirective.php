<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Unit\DirectiveTests;

use Closure;
use GraphQL\Executor\ExecutionResult;
use GraphQL\Language\DirectiveLocation;
use GraphQL\Type\Definition\Type;
use Rebing\GraphQL\Support\Contracts\InputDirective;
use Rebing\GraphQL\Support\Contracts\OperationDirective;
use Rebing\GraphQL\Support\Contracts\SchemaDirective;
use Rebing\GraphQL\Support\Contracts\ValueDirective;
use Rebing\GraphQL\Support\Directive;
use Rebing\GraphQL\Support\OperationParams;

/**
 * Appends a text to whatever it's used for.
 */
class SuffixDirective extends Directive implements InputDirective, OperationDirective, SchemaDirective, ValueDirective
{
    protected $attributes = [
        'name' => 'suffix',
    ];

    public function locations(): array
    {
        return [...array_values(DirectiveLocation::LOCATIONS), self::DIRECTIVE_DEFINITION];
    }

    public function args(): array
    {
        return [
            'text' => ['type' => Type::string(), 'defaultValue' => '!'],
        ];
    }

    public function transform(mixed $value, array $directiveArgs): mixed
    {
        return \is_string($value) ? $value . $directiveArgs['text'] : $value;
    }

    public function transformInput(mixed $value, array $directiveArgs): mixed
    {
        return \is_array($value)
            ? array_map(fn (mixed $item): mixed => $this->transform($item, $directiveArgs), $value)
            : $this->transform($value, $directiveArgs);
    }

    public function handleOperation(array $directiveArgs, string $schemaName, OperationParams $params, mixed $context, Closure $next): ExecutionResult
    {
        $result = $next();

        if (isset($result->data['name'])) {
            $result->data['name'] .= $directiveArgs['text'];
        }

        return $result;
    }

    public function extend(array $config, array $directiveArgs, string $location): array
    {
        $config['description'] = ($config['description'] ?? '') . $location . $directiveArgs['text'];

        return $config;
    }
}
