<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Database\SubscriptionTests;

use Closure;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\TestWith;
use Rebing\GraphQL\GraphQL;
use Rebing\GraphQL\Support\Facades\GraphQL as GraphQLFacade;
use Rebing\GraphQL\Support\Subscriptions\SubscriptionEvent;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class BroadcastSubscriptionTest extends SubscriptionTestCase
{
    /** @var list<array{string,string,array<string,mixed>}> Channel, event and payload */
    private array $messages = [];

    private ?string $failingChannel = null;

    /** @var array<string,true>|null `null` if they can't be retrieved */
    private ?array $occupiedChannels = [];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('graphql.subscriptions.driver', 'broadcast');
        // The default connection of the application is used
        $app['config']->set('broadcasting.connections.app', ['driver' => 'recording']);
        $app['config']->set('broadcasting.default', 'app');
        $app['config']->set('queue.default', 'sync');

        $broadcaster = $this->broadcaster();
        $app->extend(BroadcastManager::class, static fn (BroadcastManager $manager) => $manager->extend('recording', fn (): Broadcaster => $broadcaster));
    }

    private function broadcaster(): Broadcaster
    {
        $record = function (string $channel, string $event, array $payload): void {
            if ($channel === $this->failingChannel) {
                throw new RuntimeException('Failed');
            }

            $this->messages[] = [$channel, $event, $payload];
        };

        $occupied = fn (): array => $this->occupiedChannels ?? throw new RuntimeException('Unavailable');

        return new class($record, $occupied) extends PusherBroadcaster {
            public function __construct(private Closure $record, private Closure $occupied)
            {
            }

            public function getPusher(): object // @phpstan-ignore class.notFound (optional dependency)
            {
                return new class($this->occupied) { // @phpstan-ignore return.type
                    public function __construct(private Closure $occupied)
                    {
                    }

                    /**
                     * @param array{filter_by_prefix: string} $params
                     */
                    public function getChannels(array $params): object
                    {
                        $channels = array_filter(
                            ($this->occupied)(),
                            static fn (string $channel): bool => str_starts_with($channel, $params['filter_by_prefix']),
                            ARRAY_FILTER_USE_KEY,
                        );

                        return (object) ['channels' => (object) $channels];
                    }
                };
            }

            public function validAuthenticationResponse($request, $result): mixed
            {
                return $result;
            }

            /**
             * @param list<string> $channels
             * @param string $event
             * @param array<string,mixed> $payload
             */
            public function broadcast(array $channels, $event, array $payload = []): void
            {
                foreach ($channels as $channel) {
                    ($this->record)($channel, $event, $payload);
                }
            }
        };
    }

    private function channelFor(string $query = self::QUERY, ?string $status = null): string
    {
        $response = $this->subscribe($query, ['id' => 5, 'status' => $status], 'application/json')->assertOk()->json();

        self::assertSame(['extensions'], array_keys($response));

        $channel = $response['extensions']['subscription']['channel'];
        $this->occupiedChannels[$channel] = true;

        return $channel;
    }

    public function testEachSubscriberGetsItsOwnResult(): void
    {
        Exceptions::fake();

        $first = $this->channelFor();
        $second = $this->channelFor('subscription ($id: Int!) { postUpdated(id: $id) { title } }');
        $this->channelFor(status: 'DRAFT');

        self::assertStringStartsWith('graphql.', $first);
        self::assertNotSame($first, $second);

        PostUpdatedSubscription::publish(self::POST, 'post.5');
        PostUpdatedSubscription::publish(self::POST, 'post.6');

        self::assertSame([
            [$first, 'next', ['data' => ['postUpdated' => ['id' => 5, 'title' => 'Hello', 'status' => 'PUBLISHED']]]],
            [$second, 'next', ['data' => ['postUpdated' => ['title' => 'Hello']]]],
        ], $this->messages);
        // Rejecting an event is not an error, even though the field can't be null
        Exceptions::assertNothingReported();
    }

    public function testRequestErrorDoesNotSubscribe(): void
    {
        $result = $this->subscribe(variables: ['id' => 0], accept: 'application/json')->json();
        self::assertSame(['errors'], array_keys($result));

        Queue::fake();
        PostUpdatedSubscription::publish(self::POST, 'post.0');
        Queue::assertNothingPushed();
    }

    public function testQueueConfiguration(): void
    {
        config([
            'graphql.subscriptions.drivers.broadcast.queue_connection' => 'redis',
            'graphql.subscriptions.drivers.broadcast.queue' => 'subscriptions',
        ]);
        $this->channelFor();

        Queue::fake();
        PostUpdatedSubscription::publish(self::POST, 'post.5');

        Queue::assertPushed(SubscriptionEvent::class, static fn (SubscriptionEvent $job): bool => 'redis' === $job->connection && 'subscriptions' === $job->queue);
    }

    public function testExecutedAsTheSubscriber(): void
    {
        $this->actingAs($this->user('subscriber'));
        $channel = $this->channelFor();
        self::assertStringStartsWith('private-graphql.', $channel);

        $publisher = $this->user('publisher');
        $this->actingAs($publisher);
        PostUpdatedSubscription::publish(self::POST, 'post.5');

        self::assertSame([$channel], array_column($this->messages, 0));
        self::assertSame(['subscriber'], array_column(PostUpdatedSubscription::$users, 'name'));
        self::assertSame($publisher, Auth::user());

        User::query()->delete();
        PostUpdatedSubscription::publish(self::POST, 'post.5');
        self::assertCount(1, $this->messages);

        // The subscriber has been removed
        Queue::fake();
        PostUpdatedSubscription::publish(self::POST, 'post.5');
        Queue::assertNothingPushed();
    }

    public function testStoredContextIsUsed(): void
    {
        $contexts = [];
        PostUpdatedSubscription::$authorize = static function (mixed $root, mixed $context) use (&$contexts): bool {
            $contexts[] = $context;

            return true;
        };

        $result = GraphQLFacade::query(self::QUERY, ['id' => 5], ['context' => 'custom']);
        $this->occupiedChannels = [$result['extensions']['subscription']['channel'] => true];
        PostUpdatedSubscription::publish(self::POST, 'post.5');

        self::assertSame(['custom', 'custom'], $contexts);
    }

    public function testGuestNeverInheritsThePublisher(): void
    {
        Exceptions::fake();

        $session = new stdClass;
        $session->user = null;

        // Comparable to a user stored in the session
        Auth::viaRequest('graphql-test', static fn (): ?User => $session->user);
        config(['auth.guards.session' => ['driver' => 'graphql-test'], 'auth.defaults.guard' => 'session']);

        $this->channelFor();
        $session->user = new User;

        PostUpdatedSubscription::publish(self::POST, 'post.5');

        Exceptions::assertReported(static fn (RuntimeException $exception): bool => 'GraphQL subscriptions of guests can not be executed by the "sync" queue connection' === $exception->getMessage());
        self::assertSame([], $this->messages);
        self::assertSame([], PostUpdatedSubscription::$users);
    }

    public function testRevokedAuthorizationRemovesTheSubscriber(): void
    {
        $channel = $this->channelFor();
        PostUpdatedSubscription::$authorize = static fn (): bool => false;

        PostUpdatedSubscription::publish(self::POST, 'post.5');

        self::assertSame([[$channel, 'next'], [$channel, 'complete']], array_map(static fn (array $message): array => \array_slice($message, 0, 2), $this->messages));

        Queue::fake();
        PostUpdatedSubscription::publish(self::POST, 'post.5');
        Queue::assertNothingPushed();
    }

    public function testErrorsAreSentWithoutTrace(): void
    {
        config(['app.debug' => true]);
        $this->channelFor();
        PostUpdatedSubscription::$authorize = static fn (): bool => false;

        PostUpdatedSubscription::publish(self::POST, 'post.5');

        $error = $this->messages[0][2]['errors'][0];
        self::assertSame('Unauthorized', $error['message']);
        self::assertArrayHasKey('file', $error['extensions']);
        self::assertArrayNotHasKey('trace', $error['extensions']);
    }

    /**
     * @param string|null $expected The client to be excluded by the broadcaster
     */
    #[TestWith(['1.2', true, '1.2'])]
    #[TestWith(['1.2', false, null])]
    #[TestWith(['invalid', true, null])]
    public function testEventIsSentToOthers(string $socket, bool $toOthers, ?string $expected): void
    {
        $this->channelFor();
        request()->headers->set('X-Socket-ID', $socket);

        PostUpdatedSubscription::publish(self::POST, 'post.5', $toOthers);

        self::assertCount(1, $this->messages);
        self::assertSame($expected, $this->messages[0][2]['socket'] ?? null);
    }

    public function testRevocationIsSentToEveryone(): void
    {
        $this->channelFor();
        PostUpdatedSubscription::$authorize = static fn (): bool => false;
        request()->headers->set('X-Socket-ID', '1.2');

        PostUpdatedSubscription::publish(self::POST, 'post.5', toOthers: true);

        self::assertSame(['next', 'complete'], array_column($this->messages, 1));
        self::assertArrayNotHasKey('socket', $this->messages[0][2]);
    }

    public function testEncryptedChannels(): void
    {
        config(['graphql.subscriptions.drivers.broadcast.encrypted' => true]);

        $guest = $this->channelFor();
        $this->actingAs($this->user('Alice'));
        $user = $this->channelFor();

        self::assertStringStartsWith('graphql.', $guest);
        self::assertStringStartsWith('private-encrypted-graphql.', $user);
        self::assertTrue($this->canJoin($user));

        Auth::forgetGuards();
        PostUpdatedSubscription::publish(self::POST, 'post.5');

        self::assertSame([$guest, $user], array_column($this->messages, 0));
    }

    public function testFailingSubscriberDoesNotAffectOthers(): void
    {
        Exceptions::fake();

        $this->failingChannel = $this->channelFor();
        $second = $this->channelFor();

        PostUpdatedSubscription::publish(self::POST, 'post.5');

        self::assertSame([$second], array_column($this->messages, 0));
        Exceptions::assertReported(static fn (RuntimeException $exception): bool => 'Failed' === $exception->getMessage());
    }

    public function testDeliveredIfOccupiedChannelsAreUnknown(): void
    {
        $channel = $this->channelFor();
        $this->occupiedChannels = null;

        PostUpdatedSubscription::publish(self::POST, 'post.5');

        self::assertSame([$channel], array_column($this->messages, 0));
    }

    public function testChannelIsOnlyAccessibleBySubscriber(): void
    {
        $subscriber = $this->user('subscriber');
        $this->actingAs($subscriber);
        $channel = $this->channelFor();
        self::assertTrue($this->canJoin($channel));

        $this->actingAs($this->user('other'));
        self::assertFalse($this->canJoin($channel));

        // The same id, but another model
        $admin = new class extends User {};
        $admin->setAttribute('id', $subscriber->getKey());
        $this->actingAs($admin);
        self::assertFalse($this->canJoin($channel));
    }

    /**
     * @param string|null $configured Guard configured for the schema, otherwise selected by the middleware
     */
    #[TestWith([null])]
    #[TestWith(['token'])]
    public function testSubscriberIsAuthenticatedByAnotherGuard(?string $configured): void
    {
        $subscriber = $this->user('subscriber');
        Auth::viaRequest('graphql-test', static fn (Request $request): ?User => $request->hasHeader('X-Token') ? $subscriber : null);
        config([
            'auth.guards.token' => ['driver' => 'graphql-test'],
            'graphql.schemas.default.group_attributes.guard' => $configured,
        ]);
        // Like `routes/channels.php`, i.e. before any middleware
        $this->app->make(Factory::class);

        if (null === $configured) {
            Route::getRoutes()->getByName('graphql')?->middleware('auth:token');
        }

        $this->withHeader('X-Token', 'x');
        $channel = $this->channelFor();

        // The middleware also applies to the authorization endpoint
        Auth::forgetGuards();
        Auth::shouldUse($configured ? 'web' : 'token');
        request()->headers->set('X-Token', 'x');
        self::assertTrue($this->canJoin($channel));

        // Being someone else for the default guard doesn't matter
        $this->actingAs($this->user('other'), 'web');
        self::assertTrue($this->canJoin($channel));

        PostUpdatedSubscription::publish(self::POST, 'post.5');
        self::assertSame([$channel], array_column($this->messages, 0));
        self::assertTrue($subscriber->is(PostUpdatedSubscription::$users[0]));
        self::assertSame('web', Auth::getDefaultDriver());
    }

    private function canJoin(string $channel): bool
    {
        $request = request()->merge(['channel_name' => $channel]);
        $request->setUserResolver(static fn (?string $guard = null): ?Authenticatable => Auth::guard($guard)->user());

        try {
            return $this->app->make(Factory::class)->connection()->auth($request);
        } catch (AccessDeniedHttpException) {
            return false;
        }
    }

    public function testSubscriberMayBeDisconnectedForSomeTime(): void
    {
        $channel = $this->channelFor();
        $this->travel(2)->hours();

        self::assertSame(0, $this->countDelivered([]));
        $this->travel(5)->minutes();
        self::assertSame(1, $this->countDelivered([$channel => true]));

        // Starts from the beginning after each reconnect
        $this->travel(1)->hours();
        self::assertSame(0, $this->countDelivered([]));
        $this->travel(5)->minutes();
        self::assertSame(1, $this->countDelivered([$channel => true]));

        // Counts from the first missed event, not from the last one
        for ($i = 0; $i < 3; $i++) {
            self::assertSame(0, $this->countDelivered([]));
            $this->travel(6)->minutes();
        }
        self::assertSame(0, $this->countDelivered([$channel => true]));
    }

    /**
     * @param array<string,true> $occupiedChannels
     * @phpstan-impure
     */
    private function countDelivered(array $occupiedChannels): int
    {
        $this->occupiedChannels = $occupiedChannels;
        $this->messages = [];
        PostUpdatedSubscription::publish(self::POST, 'post.5');

        return \count($this->messages);
    }

    public function testActiveSubscriptionDoesNotExpire(): void
    {
        $this->channelFor();

        for ($i = 1; $i <= 3; $i++) {
            $this->travel(20)->hours();
            PostUpdatedSubscription::publish(self::POST, 'post.5');
            self::assertCount($i, $this->messages);
        }

        $this->travel(25)->hours();
        PostUpdatedSubscription::publish(self::POST, 'post.5');
        self::assertCount(3, $this->messages);
    }

    public function testExpiredSubscribersAreRemovedWithoutEvents(): void
    {
        // Each subscription keeps the topic from expiring, but not the others
        $this->channelFor();
        $this->travel(20)->hours();
        $second = $this->channelFor();
        $this->travel(20)->hours();
        $third = $this->channelFor();

        /** @var array<string,mixed> $topic */
        $topic = Cache::get('graphql:subscriptions:topic:' . hash('sha256', PostUpdatedSubscription::class . ':post.5'));

        self::assertSame([$second, $third], array_map(static fn (int|string $id): string => "graphql.$id", array_keys($topic)));
    }

    public function testConcurrentSubscribersAreNotLost(): void
    {
        $this->assertUpdatedAtomically(
            'graphql:subscriptions:topic:' . hash('sha256', PostUpdatedSubscription::class . ':post.5'),
            fn () => $this->channelFor(),
        );
    }

    public function testUnreadableSubscriberDoesNotAffectOthers(): void
    {
        $unreadable = $this->channelFor();
        $channel = $this->channelFor();

        $key = 'graphql:subscriptions:subscriber:' . substr($unreadable, \strlen('graphql.'));
        self::assertTrue(Cache::has($key));
        Cache::put($key, (new Encrypter(str_repeat('x', 32), 'AES-256-CBC'))->encrypt('x'));

        PostUpdatedSubscription::publish(self::POST, 'post.5');

        self::assertSame([$channel], array_column($this->messages, 0));
        self::assertFalse(Cache::has($key));
    }

    public function testSubscribersAreProcessedInChunks(): void
    {
        for ($i = 0; $i < 51; $i++) {
            $this->channelFor();
        }

        PostUpdatedSubscription::publish(self::POST, 'post.5');
        self::assertCount(51, array_unique(array_column($this->messages, 0)));

        Queue::fake();
        PostUpdatedSubscription::publish(self::POST, 'post.5');
        Queue::assertPushed(SubscriptionEvent::class, 2);
    }

    public function testNestedModelsAreNotShared(): void
    {
        $this->channelFor();
        $this->channelFor();

        $seen = [];
        PostUpdatedSubscription::$authorize = static function (array $root) use (&$seen): bool {
            $seen[] = $root['user']->relationLoaded('secret');
            $root['user']->setRelation('secret', null);

            return true;
        };
        PostUpdatedSubscription::publish(self::POST + ['user' => $this->user('x')], 'post.5');

        self::assertSame([false, false], $seen);
    }

    public function testBootingDoesNotResolveGraphQL(): void
    {
        $this->app->forgetInstance(GraphQL::class);
        $this->app->forgetInstance(BroadcastManager::class);
        $resolved = false;
        $this->app->resolving(GraphQL::class, static function () use (&$resolved): void {
            $resolved = true;
        });

        $this->app->make(BroadcastManager::class);

        self::assertFalse($resolved);
    }

    public function testSchemaCanSelectAnotherDriver(): void
    {
        config([
            'graphql.subscriptions.driver' => 'sse',
            'graphql.schemas.default.subscription_driver' => 'broadcast',
        ]);

        $this->actingAs($this->user('subscriber'));
        $channel = $this->channelFor();
        self::assertTrue($this->canJoin($channel));

        PostUpdatedSubscription::publish(self::POST, 'post.5');
        self::assertSame([$channel], array_column($this->messages, 0));
    }
}
