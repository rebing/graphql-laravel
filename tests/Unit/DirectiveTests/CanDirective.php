<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Unit\DirectiveTests;

use Closure;
use GraphQL\Language\DirectiveLocation;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Illuminate\Support\Facades\Gate;
use Rebing\GraphQL\Error\AuthorizationError;
use Rebing\GraphQL\Support\Contracts\FieldDirective;
use Rebing\GraphQL\Support\Directive;

/**
 * Example of a `FieldDirective`: wraps the resolver of a field.
 */
class CanDirective extends Directive implements FieldDirective
{
    protected $attributes = [
        'name' => 'can',
        'description' => 'Requires an ability of the user',
    ];

    public function locations(): array
    {
        // Only within the schema, as clients must not decide about it
        return [
            DirectiveLocation::FIELD_DEFINITION,
            DirectiveLocation::OBJECT,
        ];
    }

    public function args(): array
    {
        return [
            'ability' => ['type' => Type::nonNull(Type::string())],
        ];
    }

    public function handle(array $directiveArgs, mixed $root, array $args, mixed $context, ResolveInfo $info, Closure $next): mixed
    {
        if (Gate::denies($directiveArgs['ability'], [$root])) {
            throw new AuthorizationError('Unauthorized');
        }

        return $next($root, $args, $context, $info);
    }
}
