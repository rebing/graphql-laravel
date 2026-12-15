<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support\Contracts;

use GraphQL\Executor\ExecutionResult;
use Rebing\GraphQL\Support\Subscriptions\SubscriptionEvent;
use Rebing\GraphQL\Support\Subscriptions\SubscriptionOperation;

interface SubscriptionDriver
{
    /**
     * Establish a subscription which is already validated and authorized.
     *
     * The result is the response to the request of the client.
     */
    public function subscribe(SubscriptionOperation $operation): ExecutionResult;

    /**
     * Make the event available to all subscribers of its topic.
     */
    public function publish(SubscriptionEvent $event): void;
}
