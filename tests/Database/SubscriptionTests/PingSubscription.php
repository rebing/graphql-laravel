<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Database\SubscriptionTests;

use GraphQL\Type\Definition\Type;
use Rebing\GraphQL\Support\Subscription;

/**
 * Only consists of what's required.
 */
class PingSubscription extends Subscription
{
    protected $attributes = [
        'name' => 'ping',
    ];

    public function type(): Type
    {
        return Type::string();
    }
}
