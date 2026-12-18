<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support\Contracts;

use Closure;
use GraphQL\Type\Definition\ResolveInfo;

/**
 * A directive wrapping the resolver of a field, like a resolver middleware.
 *
 * Used for FIELD, FIELD_DEFINITION and all the fields directly within a
 * FRAGMENT_SPREAD, INLINE_FRAGMENT, FRAGMENT_DEFINITION or OBJECT.
 * Takes precedence over `ValueDirective::transform()` for these locations.
 */
interface FieldDirective
{
    /**
     * Not calling `$next` also skips the authorization, validation and privacy of the field.
     *
     * @param array<string,mixed> $directiveArgs
     * @param array<string,mixed> $args Arguments of the field
     */
    public function handle(array $directiveArgs, mixed $root, array $args, mixed $context, ResolveInfo $info, Closure $next): mixed;
}
