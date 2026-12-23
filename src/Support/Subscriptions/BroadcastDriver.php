<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support\Subscriptions;

use __PHP_Incomplete_Class;
use Closure;
use GraphQL\Executor\ExecutionResult;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Contracts\Broadcasting\Factory as BroadcastFactory;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Rebing\GraphQL\GraphQL;
use Rebing\GraphQL\Support\Contracts\SubscriptionDriver;
use RuntimeException;
use Throwable;
use TypeError;

/**
 * Executes the subscriptions on the queue and delivers the results via Laravel broadcasting.
 *
 * Each subscriber gets its own channel, on which the same messages as for
 * "GraphQL over SSE" are sent: `next` with a GraphQL result and `complete`.
 *
 * The operations of the subscribers are kept in the cache. They are encrypted,
 * which also ensures that only trusted data is unserialized.
 */
class BroadcastDriver implements SubscriptionDriver
{
    private const PREFIX = 'graphql:subscriptions:subscriber:';
    private const TOPIC_PREFIX = 'graphql:subscriptions:topic:';

    public const NAME = 'broadcast';

    public const CHANNEL_PREFIX = 'graphql.';

    /** Seconds a client may be disconnected, counting from the first event it misses. */
    private const DISCONNECT_TIMEOUT = 600;

    /** Number of subscribers per job. */
    private const CHUNK_SIZE = 50;

    public function __construct(
        private readonly GraphQL $graphql,
        private readonly Repository $cache,
        private readonly Encrypter $encrypter,
        private readonly BroadcastFactory $broadcasting,
        private readonly Dispatcher $bus,
        private readonly AuthFactory $auth,
        private readonly ExceptionHandler $exceptions,
        /** `null` for the default connection */
        private readonly ?string $connection,
        private readonly ?string $queueConnection,
        private readonly ?string $queue,
        private readonly int $ttl,
        private readonly bool $encrypted,
    ) {
    }

    public function subscribe(SubscriptionOperation $operation): ExecutionResult
    {
        $id = Str::random(40);

        $this->addSubscriber($id, $operation);

        return new ExecutionResult(null, [], [
            'subscription' => [
                'channel' => $this->channel($id, $operation),
            ],
        ]);
    }

    public function publish(SubscriptionEvent $event): void
    {
        foreach (array_chunk(array_keys($this->subscribersOf($event->topic)), self::CHUNK_SIZE) as $chunk) {
            $job = clone $event;
            $job->subscribers = $chunk;

            $this->bus->dispatch($job->onConnection($this->queueConnection)->onQueue($this->queue));
        }
    }

    /**
     * Execute the operations of the subscribers and broadcast the results.
     */
    public function deliver(SubscriptionEvent $event): void
    {
        $broadcaster = $this->broadcasting->connection($this->connection);
        $occupied = $this->occupiedChannels($broadcaster);
        $serializedEvent = serialize($event);
        $connected = $disconnected = $gone = [];

        foreach ($event->subscribers as $id) {
            try {
                $operation = $this->findSubscriber($id);

                if (null === $operation) {
                    $gone[] = $id;

                    continue;
                }

                $channel = $this->channel($id, $operation);

                if (null !== $occupied && !isset($occupied[$channel])) {
                    $disconnected[] = $id;

                    continue;
                }

                // A separate instance each, as e.g. relations loaded for one
                // subscriber must not be visible to others
                /** @var SubscriptionEvent $ownEvent */
                $ownEvent = \Safe\unserialize($serializedEvent);

                if ($this->deliverTo($broadcaster, $channel, $operation, $ownEvent)) {
                    $connected[] = $id;
                } else {
                    $gone[] = $id;
                }
            } catch (Throwable $exception) {
                // Must not affect the other subscribers
                $this->exceptions->report($exception);
            }
        }

        $this->updateSubscribers($event->topic, $connected, $disconnected, $gone);
    }

    /**
     * @return bool Whether the subscription is still active
     */
    private function deliverTo(Broadcaster $broadcaster, string $channel, SubscriptionOperation $operation, SubscriptionEvent $event): bool
    {
        $result = $this->actingAs(
            $operation->user,
            $operation->guard,
            function () use ($operation, $event): ?array {
                $result = $operation->execute($this->graphql, $event);

                // Includes the conversion, as it reports the errors, which are meaningless if skipped
                return $event->skipped ? null : $result->toArray();
            },
        );

        if (null !== $result) {
            // Only there if `app.debug` is enabled, but exceeds the message size limits of e.g. Reverb
            foreach (array_keys($result['errors'] ?? []) as $index) {
                unset($result['errors'][$index]['extensions']['trace']);
            }

            // Broadcasters take the `socket` to exclude from the payload
            if ($event->socket && !$event->revoked && $this->isValidSocket($broadcaster, $event->socket)) {
                $result['socket'] = $event->socket;
            }

            $broadcaster->broadcast([$channel], 'next', $result);
        }

        if ($event->revoked) {
            $broadcaster->broadcast([$channel], 'complete');
        }

        return !$event->revoked;
    }

    /**
     * It's sent by the client and Pusher fails if it's invalid, i.e. nobody would receive the event.
     */
    private function isValidSocket(Broadcaster $broadcaster, string $socket): bool
    {
        return !$broadcaster instanceof PusherBroadcaster || \Safe\preg_match('/\A\d+\.\d+\z/', $socket);
    }

    /**
     * @param callable(): (array<string,mixed>|null) $callback
     * @return array<string,mixed>|null
     */
    private function actingAs(?Authenticatable $user, string $guardName, callable $callback): ?array
    {
        $previousDefault = $this->auth->getDefaultDriver();
        $guard = $this->auth->guard($guardName);
        $previousUser = $guard->hasUser() ? $guard->user() : null;

        $setUser = static function (?Authenticatable $user) use ($guard): void {
            if (null !== $user) {
                $guard->setUser($user);
            } elseif (method_exists($guard, 'forgetUser')) {
                $guard->forgetUser();
            }
        };

        try {
            $setUser($user);

            // Happens if executed within the request of the publisher
            if (null === $user && null !== $guard->user()) {
                throw new RuntimeException('GraphQL subscriptions of guests can not be executed by the "sync" queue connection');
            }

            $this->auth->shouldUse($guardName);

            return $callback();
        } finally {
            $setUser($previousUser);
            $this->auth->shouldUse($previousDefault);
        }
    }

    /**
     * Guests can't join private channels. As the name of the channel can't be
     * guessed and is only known to the subscriber, a public one is fine for them.
     */
    private function channel(string $id, SubscriptionOperation $operation): string
    {
        return ($operation->user ? $this->privatePrefix() : '') . self::CHANNEL_PREFIX . $id;
    }

    private function privatePrefix(): string
    {
        return $this->encrypted ? 'private-encrypted-' : 'private-';
    }

    /**
     * @return array<string,mixed>|null Keyed by the name of the channel, `null` if unknown
     */
    private function occupiedChannels(Broadcaster $broadcaster): ?array
    {
        if (!$broadcaster instanceof PusherBroadcaster) {
            return null;
        }

        try {
            $channels = [];

            foreach ([$this->privatePrefix(), ''] as $visibility) {
                $response = $broadcaster->getPusher()->getChannels(['filter_by_prefix' => $visibility . self::CHANNEL_PREFIX]); // @phpstan-ignore class.notFound (optional dependency)
                $channels += (array) ($response->channels ?? []);
            }

            return $channels;
        } catch (Throwable $exception) {
            $this->exceptions->report($exception);

            return null;
        }
    }

    /**
     * Whether the user may join the channel with the given id.
     */
    public function canJoin(Authenticatable $user, string $id): bool
    {
        $operation = $this->findSubscriber($id);

        if (null === $operation?->user) {
            return false;
        }

        // The client may be authenticated by multiple guards
        foreach ([$user, $this->auth->guard($operation->guard)->user()] as $candidate) {
            if (null !== $candidate &&
                $operation->user::class === $candidate::class &&
                $candidate->getAuthIdentifier() === $operation->user->getAuthIdentifier()) {
                return true;
            }
        }

        return false;
    }

    private function addSubscriber(string $id, SubscriptionOperation $operation): void
    {
        $this->cache->put(self::PREFIX . $id, $this->encrypter->encrypt($operation), $this->ttl);

        $this->updateTopic($operation->topic, fn (array $ids): array => $ids + [$id => [$this->expiresAt(), 0]]);
    }

    /**
     * Expired subscribers are left out, so they're removed by the next update
     * of the topic, without waiting for an event.
     *
     * @return array<string,array{int,int}> Identifiers of the subscribers with
     *                                      when they expire and since when they're disconnected, otherwise 0
     */
    private function subscribersOf(string $topic): array
    {
        /** @var array<string,array{int,int}> $ids */
        $ids = $this->cache->get($this->topicKey($topic), []);
        $now = now()->getTimestamp();

        return array_filter($ids, static fn (array $subscriber): bool => $subscriber[0] > $now);
    }

    private function expiresAt(): int
    {
        return now()->getTimestamp() + $this->ttl;
    }

    /**
     * @return SubscriptionOperation|null `null` if it expired or can't be restored anymore
     */
    private function findSubscriber(string $id): ?SubscriptionOperation
    {
        /** @var string|null $value */
        $value = $this->cache->get(self::PREFIX . $id);

        if (null === $value) {
            return null;
        }

        try {
            $operation = $this->encrypter->decrypt($value);
        } catch (DecryptException|ModelNotFoundException|TypeError) { // @phpstan-ignore catch.neverThrown, catch.neverThrown (thrown while unserializing)
            // E.g. the key has been rotated, the user deleted or a class changed
            return null;
        }

        return $operation instanceof SubscriptionOperation && !$operation->context instanceof __PHP_Incomplete_Class
            ? $operation
            : null;
    }

    /**
     * @param list<string> $connected Kept from expiring
     * @param list<string> $disconnected
     * @param list<string> $gone
     */
    private function updateSubscribers(string $topic, array $connected, array $disconnected, array $gone): void
    {
        foreach ($gone as $id) {
            $this->cache->forget(self::PREFIX . $id);
        }

        foreach ($connected as $id) {
            /** @var string|null $value */
            $value = $this->cache->get(self::PREFIX . $id);

            if (null !== $value) {
                $this->cache->put(self::PREFIX . $id, $value, $this->ttl);
            }
        }

        $this->updateTopic($topic, function (array $ids) use ($connected, $disconnected, $gone): array {
            $ids = array_diff_key($ids, array_flip($gone));

            foreach (array_intersect($connected, array_keys($ids)) as $id) {
                $ids[$id] = [$this->expiresAt(), 0];
            }

            foreach (array_intersect($disconnected, array_keys($ids)) as $id) {
                $ids[$id][1] = $ids[$id][1] ?: now()->getTimestamp();

                if (now()->getTimestamp() - $ids[$id][1] > self::DISCONNECT_TIMEOUT) {
                    unset($ids[$id]);
                    $this->cache->forget(self::PREFIX . $id);
                }
            }

            return $ids;
        });
    }

    /**
     * @param Closure(array<string,array{int,int}>): array<string,array{int,int}> $update
     */
    private function updateTopic(string $topic, Closure $update): void
    {
        $key = $this->topicKey($topic);

        /** @var LockProvider $store Ensured by `SubscriptionManager` */
        $store = $this->cache->getStore();
        $store->lock("$key:lock", 10)->block(5, function () use ($key, $topic, $update): void {
            $ids = $update($this->subscribersOf($topic));

            if ($ids) {
                $this->cache->put($key, $ids, $this->ttl);
            } else {
                $this->cache->forget($key);
            }
        });
    }

    private function topicKey(string $topic): string
    {
        return self::TOPIC_PREFIX . hash('sha256', $topic);
    }
}
