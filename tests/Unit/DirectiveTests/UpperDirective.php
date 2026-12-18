<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Unit\DirectiveTests;

use GraphQL\Language\DirectiveLocation;
use Rebing\GraphQL\Support\Contracts\ValueDirective;
use Rebing\GraphQL\Support\Directive;

/**
 * Example of a `ValueDirective`: changes resolved values.
 */
class UpperDirective extends Directive implements ValueDirective
{
    protected $attributes = [
        'name' => 'upper',
        'description' => 'Converts the value to upper case',
    ];

    public function locations(): array
    {
        return [
            // Used by clients in their operations
            DirectiveLocation::FIELD,
            DirectiveLocation::FRAGMENT_SPREAD,
            DirectiveLocation::INLINE_FRAGMENT,
            DirectiveLocation::FRAGMENT_DEFINITION,
            // Used within the schema
            DirectiveLocation::FIELD_DEFINITION,
            DirectiveLocation::OBJECT,
            DirectiveLocation::SCALAR,
        ];
    }

    public function transform(mixed $value, array $directiveArgs): mixed
    {
        return \is_string($value) ? mb_strtoupper($value) : $value;
    }
}
