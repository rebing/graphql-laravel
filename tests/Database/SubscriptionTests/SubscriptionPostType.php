<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Database\SubscriptionTests;

use GraphQL\Type\Definition\Type;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\Type as GraphQLType;

class SubscriptionPostType extends GraphQLType
{
    protected $attributes = [
        'name' => 'SubscriptionPost',
    ];

    public function fields(): array
    {
        return [
            'id' => ['type' => Type::nonNull(Type::int())],
            'title' => ['type' => Type::string()],
            'status' => ['type' => GraphQL::type('SubscriptionStatus')],
        ];
    }
}
