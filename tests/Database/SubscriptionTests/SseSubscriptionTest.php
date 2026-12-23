<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Database\SubscriptionTests;

use GraphQL\Type\Definition\ResolveInfo;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Rebing\GraphQL\Support\Contracts\SubscriptionDriver;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\Subscriptions\SubscriptionManager;
use RuntimeException;

class SseSubscriptionTest extends SubscriptionTestCase
{
    public function testEventsAreStreamed(): void
    {
        config(['graphql.json_encoding_options' => JSON_PRETTY_PRINT]);

        // Events are only recorded if there is already another subscriber
        $this->subscribe();
        PostUpdatedSubscription::publish(['title' => 'Before'] + self::POST, 'post.5');

        $response = $this->subscribe();

        PostUpdatedSubscription::publish(self::POST, 'post.5');
        PostUpdatedSubscription::publish(['title' => "Multiple\nlines"] + self::POST, 'post.5');
        PostUpdatedSubscription::publish(['id' => 6] + self::POST, 'post.6');
        PostUpdatedSubscription::publish(self::POST);

        $response->assertOk()->assertHeader('X-Accel-Buffering', 'no');

        // No "complete", as the client is supposed to reconnect after the maximum duration
        self::assertSame([
            ['next', ['data' => ['postUpdated' => ['id' => 5, 'title' => 'Hello', 'status' => 'PUBLISHED']]]],
            ['next', ['data' => ['postUpdated' => ['id' => 5, 'title' => "Multiple\nlines", 'status' => 'PUBLISHED']]]],
        ], $this->events($response));
    }

    public function testStartsWithKeepAlive(): void
    {
        self::assertSame(":\n\n", $this->subscribe()->streamedContent());
    }

    public function testMinimalSubscriptionWithFragmentAndAlias(): void
    {
        $response = $this->subscribe('subscription { ...F } fragment F on Subscription { ... { foo: ping } }', null);

        PingSubscription::publish('pong');

        self::assertSame([['next', ['data' => ['foo' => 'pong']]]], $this->events($response));
    }

    public function testFilterReceivesInternalValues(): void
    {
        $response = $this->subscribe(variables: ['id' => 5, 'status' => 'DRAFT']);

        PostUpdatedSubscription::publish(self::POST, 'post.5');
        PostUpdatedSubscription::publish(['status' => 1] + self::POST, 'post.5');

        self::assertSame([
            ['next', ['data' => ['postUpdated' => ['id' => 5, 'title' => 'Hello', 'status' => 'DRAFT']]]],
        ], $this->events($response));
    }

    public function testEventIsSentToOthers(): void
    {
        $own = $this->withHeader('X-Socket-ID', 'a')->subscribe();
        $other = $this->withHeader('X-Socket-ID', 'b')->subscribe();
        $unknown = $this->withoutHeader('X-Socket-ID')->subscribe();

        request()->headers->set('X-Socket-ID', 'a');
        PostUpdatedSubscription::publish(self::POST, 'post.5', toOthers: true);

        self::assertSame([0, 1, 1], array_map(fn (TestResponse $response): int => \count($this->events($response)), [$own, $other, $unknown]));
    }

    public function testExceptionsWhilePublishing(): void
    {
        Exceptions::fake();
        $driver = $this->mock(SubscriptionDriver::class);
        $driver->shouldReceive('publish')->andThrow(new RuntimeException('Unavailable'));
        $this->app->make(SubscriptionManager::class)->extend('failing', fn (): SubscriptionDriver => $driver);
        config(['graphql.subscriptions.driver' => 'failing']);

        $rescued = new class extends PingSubscription implements ShouldRescue {
        };
        DB::transaction(static fn () => $rescued::publish());
        Exceptions::assertReported(RuntimeException::class);

        $this->expectExceptionMessage('Unavailable');
        PingSubscription::publish();
    }

    public function testExecutionErrorsDoNotEndTheSubscription(): void
    {
        $response = $this->subscribe();

        PostUpdatedSubscription::publish(['title' => 'No id'], 'post.5');
        PostUpdatedSubscription::publish(self::POST, 'post.5');

        $events = $this->events($response);
        self::assertCount(2, $events);
        self::assertArrayHasKey('errors', $events[0][1]);
        self::assertSame('Hello', $events[1][1]['data']['postUpdated']['title']);
    }

    /**
     * @param array<string,mixed> $variables
     */
    #[DataProvider('dataForRequestErrors')]
    public function testRequestErrors(string $query, array $variables, string $message): void
    {
        $response = $this->subscribe($query, $variables);

        PostUpdatedSubscription::publish(self::POST, 'post.5');

        $events = $this->events($response);
        self::assertSame(['next', 'complete'], array_column($events, 0));
        self::assertArrayNotHasKey('data', $events[0][1]);
        self::assertStringContainsString($message, implode("\n", array_column($events[0][1]['errors'], 'message')));
    }

    /**
     * @return array<string,array{string,array<string,mixed>,string}>
     */
    public static function dataForRequestErrors(): array
    {
        return [
            'syntax' => ['subscription {', [], 'Syntax Error'],
            'unknown field' => ['subscription { nope }', [], 'Cannot query field "nope"'],
            'variables' => [self::QUERY, ['id' => 'x'], 'Variable "$id" got invalid value'],
            'rules' => [self::QUERY, ['id' => 0], 'validation'],
            'multiple fields' => ['subscription { ping legacy }', [], 'must select only one top level field'],
            'multiple fields via fragment' => ['subscription { ping ...F } fragment F on Subscription { foo: ping }', [], 'must select only one top level field'],
            'recursive fragment' => ['subscription { ...F } fragment F on Subscription { ...F }', [], 'Cannot spread fragment "F" within itself'],
        ];
    }

    public function testUnauthorizedWhenSubscribing(): void
    {
        PostUpdatedSubscription::$authorize = static fn (mixed $root): bool => null !== $root;

        $events = $this->events($this->subscribe());
        self::assertSame(['next', 'complete'], array_column($events, 0));
        self::assertSame(['errors'], array_keys($events[0][1]));
        self::assertSame('Unauthorized', $events[0][1]['errors'][0]['message']);
    }

    public function testRevokedAuthorizationCompletesTheSubscription(): void
    {
        PostUpdatedSubscription::$authorize = static fn (mixed $root): bool => 'Secret' !== ($root['title'] ?? null);

        $response = $this->subscribe();

        PostUpdatedSubscription::publish(self::POST, 'post.5');
        PostUpdatedSubscription::publish(['title' => 'Secret'] + self::POST, 'post.5');
        PostUpdatedSubscription::publish(self::POST, 'post.5');

        $events = $this->events($response);
        self::assertSame(['next', 'next', 'complete'], array_column($events, 0));
        self::assertSame('Unauthorized', $events[1][1]['errors'][0]['message']);
    }

    public function testEventsAreAuthorizedWithoutCustomResolver(): void
    {
        $subscription = new class extends PingSubscription {
            public function authorize($root, array $args, $ctx, ?ResolveInfo $resolveInfo = null): bool
            {
                return null === $root;
            }
        };
        config(['graphql.schemas.default.subscription' => [$subscription]]);

        $response = $this->subscribe('subscription { ping }', null);
        $subscription::publish('secret');

        $events = $this->events($response);
        self::assertSame(['next', 'complete'], array_column($events, 0));
        self::assertSame('Unauthorized', $events[0][1]['errors'][0]['message']);
    }

    public function testAuthorizationIsBasedOnTheCurrentStateOfTheUser(): void
    {
        $user = $this->user('old');
        PostUpdatedSubscription::$authorize = static fn (mixed $root, ?User $context): bool => null === $root || 'new' === $context?->getAttribute('name');

        $response = $this->actingAs($user)->subscribe();
        DB::table('users')->update(['name' => 'new']);
        PostUpdatedSubscription::publish(self::POST, 'post.5');

        self::assertArrayHasKey('data', $this->events($response)[0][1]);
        self::assertSame([$user], PostUpdatedSubscription::$users);

        $response = $this->subscribe();
        User::query()->delete();
        PostUpdatedSubscription::publish(self::POST, 'post.5');

        self::assertSame([['complete', null]], $this->events($response));
    }

    public function testModelsAreRetrievedAgain(): void
    {
        $response = $this->subscribe('subscription { ping }', null);

        $updated = $this->user('old');
        PingSubscription::publish($updated);
        DB::table('users')->update(['name' => 'new']);

        $deleted = $this->user('deleted');
        PingSubscription::publish($deleted);
        $deleted->delete();

        self::assertSame([['next', ['data' => ['ping' => (string) $updated->fresh()]]]], $this->events($response));
    }

    public function testPublishedAfterCommit(): void
    {
        $response = $this->subscribe('subscription { ping }', null);

        DB::transaction(static function (): void {
            PingSubscription::publish('committed');
            DB::table('users')->delete();
            PingSubscription::publish('too');
        });

        DB::beginTransaction();
        PingSubscription::publish('rolled back');
        DB::rollBack();

        self::assertSame(['committed', 'too'], array_map(static fn (array $event): string => $event[1]['data']['ping'], $this->events($response)));
    }

    public function testStreamIsKeptOpen(): void
    {
        config([
            'graphql.subscriptions.drivers.sse.max_duration' => 1,
            'graphql.subscriptions.drivers.sse.poll_interval' => 50,
            'graphql.subscriptions.drivers.sse.keep_alive' => 0,
        ]);

        $response = $this->subscribe();
        PostUpdatedSubscription::publish(self::POST, 'post.5');

        // Published while the previous event is being delivered
        PostUpdatedSubscription::$authorize = static function (array $root): bool {
            if ($root['id'] < 8) {
                PostUpdatedSubscription::publish(['id' => $root['id'] + 1] + self::POST, 'post.5');
            }

            return true;
        };

        self::assertSame([5, 6, 7, 8], array_map(static fn (array $event): int => $event[1]['data']['postUpdated']['id'], $this->events($response)));
        self::assertGreaterThan(5, substr_count($response->streamedContent(), ":\n\n"));
    }

    public function testUnencodableResultDoesNotEndTheSubscription(): void
    {
        $response = $this->subscribe();

        PostUpdatedSubscription::publish(['title' => "\xff"] + self::POST, 'post.5');
        PostUpdatedSubscription::publish(self::POST, 'post.5');

        $events = $this->events($response);
        self::assertSame(['next', ['errors' => [['message' => 'Internal server error']]]], $events[0]);
        self::assertSame('Hello', $events[1][1]['data']['postUpdated']['title']);
    }

    public function testFailureCompletesTheSubscriptionWithAnError(): void
    {
        Exceptions::fake();

        $response = $this->subscribe();
        PostUpdatedSubscription::publish(self::POST, 'post.5');
        config(['graphql.execution_middleware' => ['Missing']]);

        self::assertSame([
            ['next', ['errors' => [['message' => 'Internal server error']]]],
            ['complete', null],
        ], $this->events($response));
        Exceptions::assertReported(BindingResolutionException::class);
    }

    public function testUnreadableAndOverwrittenEventsAreSkipped(): void
    {
        $response = $this->subscribe('subscription { ping }', null);

        for ($i = 1; $i <= 1001; $i++) {
            PingSubscription::publish((string) $i);
        }

        $key = 'graphql:subscriptions:events:' . hash('sha256', PingSubscription::class . ':') . ':2';
        self::assertTrue(Cache::has($key));
        Cache::put($key, [2, 'x']);

        // The first one has been overwritten, the second one is unreadable
        self::assertSame(
            array_map(strval(...), range(3, 1001)),
            array_map(static fn (array $event): string => $event[1]['data']['ping'], $this->events($response)),
        );
    }

    public function testNothingIsStoredWithoutSubscribers(): void
    {
        Event::fake([KeyWritten::class]);
        PingSubscription::publish('x');
        Event::assertNotDispatched(KeyWritten::class);
    }

    public function testConcurrentEventsAreNotLost(): void
    {
        $this->subscribe('subscription { ping }', null);

        $this->assertUpdatedAtomically(
            'graphql:subscriptions:events:' . hash('sha256', PingSubscription::class . ':'),
            static fn () => PingSubscription::publish('x'),
        );
    }

    public function testEstablishedSubscriptionIsNotAnErrorForExecutionMiddleware(): void
    {
        $result = GraphQL::queryAndReturnResult('subscription { ping }');

        self::assertSame([], $result->errors);
        self::assertArrayHasKey('errors', $result->toArray());
    }

    public function testEventStreamIsRequired(): void
    {
        $result = $this->subscribe(accept: 'application/json')->json();

        self::assertSame('This subscription requires an individual request accepting "text/event-stream"', $result['errors'][0]['message']);
        self::assertArrayNotHasKey('data', $result);
    }

    public function testBatchedSubscriptionIsRejected(): void
    {
        config(['graphql.batching.enable' => true]);

        $result = $this->postJson('/graphql', [['query' => 'subscription { ping }'], ['query' => '{ examples { test } }']], ['Accept' => 'text/event-stream'])->json();

        self::assertStringContainsString('individual request', $result[0]['errors'][0]['message']);
        self::assertArrayHasKey('data', $result[1]);
    }

    public function testQueryAsEventStream(): void
    {
        $events = $this->events($this->subscribe('{ examples { test } }', null));

        self::assertSame(['next', 'complete'], array_column($events, 0));
        self::assertCount(3, $events[0][1]['data']['examples']);
    }

    public function testClientsListingEventStreamLastGetJsonExceptForSubscriptions(): void
    {
        $accept = 'application/json, text/event-stream, multipart/mixed';

        $this->subscribe('{ examples { test } }', null, $accept)->assertHeader('Content-Type', 'application/json');
        self::assertSame([], $this->events($this->subscribe(accept: $accept)));
    }

    public function testOperationIsSelectedByName(): void
    {
        $response = $this->postJson('/graphql', [
            'query' => 'query A { examples { test } } subscription B { ping }',
            'operationName' => 'B',
        ], ['Accept' => 'text/event-stream']);
        PingSubscription::publish('pong');

        self::assertSame([['next', ['data' => ['ping' => 'pong']]]], $this->events($response));
    }

    public function testAutomaticPersistedQueries(): void
    {
        config(['graphql.apq.enable' => true, 'graphql.apq.cache_driver' => 'array']);

        $query = 'subscription { ping }';
        $extensions = ['persistedQuery' => ['version' => 1, 'sha256Hash' => hash('sha256', $query)]];
        $this->postJson('/graphql', ['query' => $query, 'extensions' => $extensions], ['Accept' => 'text/event-stream']);

        $response = $this->postJson('/graphql', ['extensions' => $extensions], ['Accept' => 'text/event-stream']);
        PingSubscription::publish('pong');

        self::assertSame([['next', ['data' => ['ping' => 'pong']]]], $this->events($response));
    }

    /**
     * @param string|null $driver `env()` converts "null" to `null`
     */
    #[TestWith(['null'])]
    #[TestWith([null])]
    public function testNullDriverExecutesSubscriptionsOnceLikeQueries(?string $driver): void
    {
        config(['graphql.subscriptions.driver' => $driver]);
        Event::fake([KeyWritten::class]);

        $response = $this->subscribe('subscription { ping }');
        PingSubscription::publish('pong');

        $response->assertHeader('Content-Type', 'application/json');
        self::assertSame(['data' => ['ping' => null]], $response->json());
        Event::assertNotDispatched(KeyWritten::class);
    }

    public function testOtherFieldsAreExecutedRightAway(): void
    {
        self::assertSame(['data' => ['legacy' => 'null']], $this->subscribe('subscription { legacy }', null, 'application/json')->json());
        self::assertSame(['data' => ['legacy' => 'string']], GraphQL::query('subscription { legacy }', null, ['rootValue' => 'x']));
    }
}
