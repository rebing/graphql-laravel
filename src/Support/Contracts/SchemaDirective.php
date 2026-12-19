<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support\Contracts;

/**
 * A directive changing a definition of the schema while it's being built.
 *
 * Used for all type system locations.
 */
interface SchemaDirective
{
    /**
     * @param array<string,mixed> $config Configuration of the definition, as used by webonyx/graphql-php
     * @param array<string,mixed> $directiveArgs
     * @param string $location See the constants of `\GraphQL\Language\DirectiveLocation`
     * @return array<string,mixed>
     */
    public function extend(array $config, array $directiveArgs, string $location): array;
}
