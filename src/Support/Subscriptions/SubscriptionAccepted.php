<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support\Subscriptions;

use RuntimeException;

/**
 * Ends the execution once the subscription has been accepted, as there's no value yet.
 *
 * Handled by `SubscriptionExecutionMiddleware`; never reaches the client.
 *
 * @internal
 */
final class SubscriptionAccepted extends RuntimeException
{
    public function __construct(
        public readonly string $topic,
        /** The context value as seen by the resolver */
        public readonly mixed $context,
    ) {
        parent::__construct();
    }
}
