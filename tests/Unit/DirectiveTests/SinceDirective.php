<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Unit\DirectiveTests;

use GraphQL\Language\DirectiveLocation;
use GraphQL\Type\Definition\Type;
use Rebing\GraphQL\Support\Contracts\SchemaDirective;
use Rebing\GraphQL\Support\Directive;

/**
 * Example of a `SchemaDirective`: changes definitions while the schema is built.
 */
class SinceDirective extends Directive implements SchemaDirective
{
    protected $attributes = [
        'name' => 'since',
        'description' => 'Documents the version a definition has been added in',
    ];

    public function locations(): array
    {
        // All locations within the schema
        return [
            DirectiveLocation::SCHEMA,
            DirectiveLocation::SCALAR,
            DirectiveLocation::OBJECT,
            DirectiveLocation::FIELD_DEFINITION,
            DirectiveLocation::ARGUMENT_DEFINITION,
            DirectiveLocation::IFACE,
            DirectiveLocation::UNION,
            DirectiveLocation::ENUM,
            DirectiveLocation::ENUM_VALUE,
            DirectiveLocation::INPUT_OBJECT,
            DirectiveLocation::INPUT_FIELD_DEFINITION,
            self::DIRECTIVE_DEFINITION,
        ];
    }

    public function args(): array
    {
        return [
            'version' => ['type' => Type::nonNull(Type::string())],
        ];
    }

    public function extend(array $config, array $directiveArgs, string $location): array
    {
        $config['description'] = trim(($config['description'] ?? '') . " Available since {$directiveArgs['version']}.");

        return $config;
    }
}
