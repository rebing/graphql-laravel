<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support\Contracts;

/**
 * A directive changing a resolved value.
 *
 * Used for the same locations as `FieldDirective`, and for the serialized value of a SCALAR.
 */
interface ValueDirective
{
    /**
     * Not called for errors.
     *
     * @param array<string,mixed> $directiveArgs
     */
    public function transform(mixed $value, array $directiveArgs): mixed;
}
