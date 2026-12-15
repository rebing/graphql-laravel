<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support\Subscriptions;

use Generator;
use GraphQL\Executor\ExecutionResult;
use Illuminate\Cache\Lock;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Rebing\GraphQL\GraphQL;
use Rebing\GraphQL\Support\Contracts\SubscriptionDriver;

/**
 * Executes the subscription within the request of the subscriber, which is kept open.
 *
 * Events are passed to it by means of a short-lived, numbered log per topic in
 * the cache. They are encrypted, which also ensures that only trusted data is
 * unserialized.
 */
class SseDriver implements SubscriptionDriver
{
    private const PREFIX = 'graphql:subscriptions:events:';

    /** Seconds an event is available. */
    private const EVENT_TTL = 60;

    /** Number of events kept per topic, older ones are overwritten. */
    private const MAX_EVENTS = 1000;

    /** Seconds without any event after which the numbering of a topic restarts. */
    private const POSITION_TTL = 86400;

    /** Seconds after which subscribers have to confirm that they're still listening. */
    private const LISTENING_INTERVAL = 20;

    /**
     * @param int $pollInterval Milliseconds between two checks for new events
     * @param int $keepAlive Seconds without any output after which a keep-alive is sent
     * @param int|null $maxDuration Seconds after which the connection is closed
     */
    public function __construct(
        private readonly GraphQL $graphql,
        private readonly Repository $cache,
        private readonly Encrypter $encrypter,
        private readonly int $pollInterval,
        private readonly int $keepAlive,
        private readonly ?int $maxDuration,
    ) {
    }

    public function subscribe(SubscriptionOperation $operation): ExecutionResult
    {
        // Done right away to not miss events until the response is being sent
        $this->listen($operation->topic);
        $position = $this->position($operation->topic);

        return new EventStream(
            $this->results($operation, $position, request()->header('X-Socket-ID')),
            $this->keepAlive,
        );
    }

    public function publish(SubscriptionEvent $event): void
    {
        $key = $this->key($event->topic);

        // Not only faster: some cache stores never clean up what isn't read anymore
        if (!$this->cache->get("$key:listening")) {
            return;
        }

        $value = $this->encrypter->encrypt($event);

        /** @var LockProvider $store Ensured by `SubscriptionManager` */
        $store = $this->cache->getStore();
        $lock = $store->lock("$key:lock", 10);

        if ($lock instanceof Lock) {
            // The default of 250ms is too long for such a short operation
            $lock->betweenBlockedAttemptsSleepFor(10);
        }

        $lock->block(5, function () use ($event, $key, $value): void {
            $position = $this->position($event->topic) + 1;

            $this->cache->put($this->eventKey($key, $position), [$position, $value], self::EVENT_TTL);
            $this->cache->put($key, $position, self::POSITION_TTL);
        });
    }

    /**
     * @return Generator<int,ExecutionResult|null,mixed,bool>
     */
    private function results(SubscriptionOperation $operation, int $position, ?string $socket): Generator
    {
        $deadline = null === $this->maxDuration
            ? null
            : microtime(true) + $this->maxDuration;

        $listeningSince = microtime(true);

        while (true) {
            if (microtime(true) - $listeningSince >= self::LISTENING_INTERVAL) {
                $this->listen($operation->topic);
                $listeningSince = microtime(true);
            }

            foreach ($this->read($operation->topic, $position) as $event) {
                if (null !== $event->socket && $event->socket === $socket) {
                    continue;
                }

                if (!$this->refresh($operation)) {
                    return true;
                }

                $result = $operation->execute($this->graphql, $event);

                if (!$event->skipped) {
                    yield $result;
                }

                if ($event->revoked) {
                    return true;
                }
            }

            if (null !== $deadline && microtime(true) >= $deadline) {
                return false;
            }

            yield null;

            usleep($this->pollInterval * 1000);
        }
    }

    /**
     * The connection may be open for a long time, but authorization has to be
     * based on the current state of the user.
     *
     * @return bool Whether the user still exists
     */
    private function refresh(SubscriptionOperation $operation): bool
    {
        try {
            if ($operation->user instanceof Model) {
                $operation->user->refresh();
            }

            if ($operation->context instanceof Model && $operation->context !== $operation->user) {
                $operation->context->refresh();
            }
        } catch (ModelNotFoundException) {
            return false;
        }

        return true;
    }

    /**
     * Events are only recorded for topics someone listens to.
     */
    private function listen(string $topic): void
    {
        $this->cache->put($this->key($topic) . ':listening', true, self::LISTENING_INTERVAL + self::EVENT_TTL);
    }

    private function position(string $topic): int
    {
        return (int) $this->cache->get($this->key($topic), 0);
    }

    /**
     * Retrieve the events after the given position, which is advanced accordingly.
     *
     * @return iterable<SubscriptionEvent>
     */
    private function read(string $topic, int &$position): iterable
    {
        $key = $this->key($topic);
        $latest = $this->position($topic);

        if ($latest < $position) {
            $position = 0;
        }

        while ($position < $latest) {
            $position++;

            /** @var array{int,string}|null $entry */
            $entry = $this->cache->get($this->eventKey($key, $position));

            // Expired or already overwritten
            if (null === $entry || $entry[0] !== $position) {
                continue;
            }

            try {
                /** @var SubscriptionEvent $event */
                $event = $this->encrypter->decrypt($entry[1]);
            } catch (DecryptException|ModelNotFoundException) { // @phpstan-ignore catch.neverThrown (thrown while unserializing)
                // The key has been rotated or the model deleted in the meantime
                continue;
            }

            yield $event;
        }
    }

    private function eventKey(string $key, int $position): string
    {
        return $key . ':' . $position % self::MAX_EVENTS;
    }

    private function key(string $topic): string
    {
        return self::PREFIX . hash('sha256', $topic);
    }
}
