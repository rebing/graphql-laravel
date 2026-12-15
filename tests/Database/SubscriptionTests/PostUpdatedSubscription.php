<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Database\SubscriptionTests;

use Closure;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Illuminate\Support\Facades\Auth;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\Subscription;

class PostUpdatedSubscription extends Subscription
{
    /** @var (Closure(mixed, mixed): bool)|null */
    public static ?Closure $authorize = null;

    /** @var list<mixed> Authenticated user for each executed event */
    public static array $users = [];

    protected $attributes = [
        'name' => 'postUpdated',
    ];

    public function type(): Type
    {
        return Type::nonNull(GraphQL::type('SubscriptionPost'));
    }

    public function args(): array
    {
        return [
            'id' => [
                'type' => Type::nonNull(Type::int()),
                'rules' => ['integer', 'min:1'],
            ],
            'status' => [
                'type' => GraphQL::type('SubscriptionStatus'),
                'alias' => 'state',
            ],
        ];
    }

    public function authorize($root, array $args, $ctx, ?ResolveInfo $resolveInfo = null): bool
    {
        return !self::$authorize || (self::$authorize)($root, $ctx);
    }

    public function topic(array $args, mixed $context): string
    {
        return "post.{$args['id']}";
    }

    public function filter(mixed $payload, array $args, mixed $context): bool
    {
        return !isset($args['state']) || $args['state'] === $payload['status'];
    }

    /**
     * @param array<string,mixed> $args
     */
    public function resolve(mixed $root, array $args, mixed $context): mixed
    {
        self::$users[] = Auth::user();

        return $root;
    }
}
