<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support\Subscriptions;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\SerializesModels;

/**
 * A published event; passed as root value when executing a subscription for it.
 *
 * Drivers may dispatch it to the queue, see `BroadcastDriver`.
 */
class SubscriptionEvent implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    /** Otherwise some subscribers may receive the event multiple times. */
    public int $tries = 1;

    public bool $deleteWhenMissingModels = true;

    /**
     * Identifiers of the subscribers to deliver the event to, if processed on the queue.
     *
     * @var list<string>
     */
    public array $subscribers = [];

    /** Set during the execution if the subscriber is not interested in the event. */
    public bool $skipped = false;

    /** Set during the execution if the subscriber is not authorized anymore. */
    public bool $revoked = false;

    public function __construct(
        public string $topic,
        public mixed $payload,
        /** Identifies the client which must not receive the event. */
        public ?string $socket = null,
    ) {
    }

    public function handle(SubscriptionManager $subscriptions): void
    {
        $driver = $subscriptions->driver(BroadcastDriver::NAME);

        if ($driver instanceof BroadcastDriver) {
            $driver->deliver($this);
        }
    }
}
