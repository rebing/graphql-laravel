<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support;

use Closure;
use GraphQL\Type\Definition\ResolveInfo;
use Rebing\GraphQL\Error\AuthorizationError;
use Rebing\GraphQL\Support\Subscriptions\SubscriptionAccepted;
use Rebing\GraphQL\Support\Subscriptions\SubscriptionEvent;
use Rebing\GraphQL\Support\Subscriptions\SubscriptionManager;

/**
 * A field of the `Subscription` root type.
 *
 * When a client subscribes, `authorize()` and the validation rules run with
 * `null` as root. Then, for each published event, the operation is executed with
 * the payload as root, unless `filter()` rejects it: `authorize()` runs again,
 * followed by `resolve()`, which is optional and defaults to returning the payload.
 */
abstract class Subscription extends Field
{
    /**
     * Publish an event to the subscribers of the given topic.
     *
     * Eloquent models are re-retrieved when the event is delivered; for deleted
     * models publish an array instead.
     *
     * Implement `Illuminate\Contracts\Broadcasting\ShouldRescue` to report
     * exceptions which occur while publishing instead of throwing them.
     *
     * @param bool $toOthers Exclude the client sending the current request, identified by its `X-Socket-ID` header
     */
    public static function publish(mixed $payload = null, string $topic = '', bool $toOthers = false): void
    {
        app()->make(SubscriptionManager::class)->publish(static::class, $payload, $topic, $toOthers);
    }

    /**
     * The topic to subscribe to, e.g. `"post.{$args['id']}"`.
     *
     * Only events published to exactly this topic are considered.
     *
     * @param array<string,mixed> $args
     */
    public function topic(array $args, mixed $context): string
    {
        return '';
    }

    /**
     * Whether the event should be delivered to the subscriber.
     *
     * @param array<string,mixed> $args
     */
    public function filter(mixed $payload, array $args, mixed $context): bool
    {
        return true;
    }

    protected function originalResolver(): Closure
    {
        $resolver = parent::originalResolver() ?? function (mixed $root, array $args, mixed $context, ResolveInfo $info): mixed {
            $this->authorizeAndValidate([$root, $args, $context, $info]);

            return $root;
        };

        return function (mixed $root, array $args, mixed $context, ResolveInfo $info) use ($resolver): mixed {
            if (!$root instanceof SubscriptionEvent) {
                if (!app()->make(SubscriptionManager::class)->isEnabledFor($info->schema)) {
                    return $resolver($root, $args, $context, $info);
                }

                $this->authorizeAndValidate([null, $args, $context, $info]);
                $args = $this->getArgs([null, $args, $context, $info]);

                throw new SubscriptionAccepted(SubscriptionManager::topic(static::class, $this->topic($args, $context)), $context);
            }

            try {
                // The arguments have already been validated when subscribing
                if (!$this->filter($root->payload, $this->getArgs([$root->payload, $args, $context, $info]), $context)) {
                    $root->skipped = true;

                    return null;
                }

                return $resolver($root->payload, $args, $context, $info);
            } catch (AuthorizationError $error) {
                $root->revoked = true;

                throw $error;
            }
        };
    }
}
