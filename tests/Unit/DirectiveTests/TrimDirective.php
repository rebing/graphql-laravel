<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Unit\DirectiveTests;

use GraphQL\Language\DirectiveLocation;
use Rebing\GraphQL\Support\Contracts\InputDirective;
use Rebing\GraphQL\Support\Directive;

/**
 * Example of an `InputDirective`: changes input values before they are validated.
 */
class TrimDirective extends Directive implements InputDirective
{
    protected $attributes = [
        'name' => 'trim',
        'description' => 'Removes surrounding whitespace',
    ];

    public function locations(): array
    {
        return [
            // Used by clients in their operations
            DirectiveLocation::VARIABLE_DEFINITION,
            // Used within the schema
            DirectiveLocation::ARGUMENT_DEFINITION,
            DirectiveLocation::INPUT_FIELD_DEFINITION,
            DirectiveLocation::INPUT_OBJECT,
            DirectiveLocation::SCALAR,
        ];
    }

    public function transformInput(mixed $value, array $directiveArgs): mixed
    {
        return match (true) {
            \is_string($value) => trim($value),
            // Lists and input objects
            \is_array($value) => array_map(fn (mixed $item): mixed => $this->transformInput($item, $directiveArgs), $value),
            default => $value,
        };
    }
}
