<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support\Subscriptions;

use GraphQL\Type\Schema;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Manager;
use Rebing\GraphQL\Exception\SchemaNotFound;
use Rebing\GraphQL\GraphQL;
use Rebing\GraphQL\Support\Contracts\SubscriptionDriver;
use Rebing\GraphQL\Support\Subscription;
use RuntimeException;
use Throwable;

/**
 * @method SubscriptionDriver driver(string|null $driver = null)
 */
class SubscriptionManager extends Manager
{
    /** Subscriptions are executed once, like queries */
    public const NULL_DRIVER = 'null';

    public function getDefaultDriver(): string
    {
        // `env()` converts "null" to `null`
        /** @var string */
        return $this->config->get('graphql.subscriptions.driver') ?? self::NULL_DRIVER;
    }

    /**
     * Whether the subscriptions of the schema are delivered by a driver.
     */
    public function isEnabledForSchema(string $schemaName): bool
    {
        return self::NULL_DRIVER !== $this->driverNameForSchema($schemaName);
    }

    /**
     * Same as `isEnabledForSchema()`, for a schema which is being executed.
     */
    public function isEnabledFor(Schema $schema): bool
    {
        $schemaName = array_search($schema, $this->container->make(GraphQL::class)->getSchemas(), true);

        return false !== $schemaName && $this->isEnabledForSchema((string) $schemaName);
    }

    public function driverForSchema(string $schemaName): SubscriptionDriver
    {
        return $this->driver($this->driverNameForSchema($schemaName));
    }

    /**
     * @param class-string<Subscription> $subscription
     */
    public function publish(string $subscription, mixed $payload, string $topic, bool $toOthers = false): void
    {
        $socket = $toOthers ? request()->header('X-Socket-ID') : null;
        $event = new SubscriptionEvent(self::topic($subscription, $topic), $payload, $socket);

        $publish = function () use ($event): void {
            foreach ($this->usedDrivers() as $driver) {
                $this->driver($driver)->publish($event);
            }
        };

        // Has to be done here, as the caller can't catch exceptions after the commit
        if (is_a($subscription, ShouldRescue::class, true)) {
            $publish = static fn () => rescue($publish);
        }

        // Subscribers must be able to see the changes the event is about
        if ($this->container->bound('db.transactions')) {
            $this->container->make('db.transactions')->addCallback($publish);
        } else {
            $publish();
        }
    }

    /**
     * The topic as seen by the drivers.
     *
     * @param class-string<Subscription> $subscription
     */
    public static function topic(string $subscription, string $topic): string
    {
        return "$subscription:$topic";
    }

    /**
     * The guard which authenticates the requests to the schema.
     *
     * @see \Rebing\GraphQL\Support\ExecutionMiddleware\AddAuthUserContextValueMiddleware
     */
    public function guardForSchema(string $schemaName): ?string
    {
        /** @var string|null */
        return $this->config->get("graphql.schemas.$schemaName.group_attributes.guard")
            ?? $this->config->get('graphql.route.group_attributes.guard');
    }

    /**
     * @internal
     */
    public function registerChannels(BroadcastManager $broadcasting): void
    {
        // Runs while booting, thus must not resolve `GraphQL` including all its types
        $schemas = $this->configuredSchemas();
        $drivers = array_map($this->driverNameForSchema(...), $schemas);

        if (!\in_array(BroadcastDriver::NAME, [$this->getDefaultDriver(), ...$drivers], true)) {
            return;
        }

        // `null` is the guard selected by the middleware of the authorization endpoint
        $guards = [null, ...array_map($this->guardForSchema(...), $schemas)];

        /** @var string|null $connection */
        $connection = $this->config->get('graphql.subscriptions.drivers.' . BroadcastDriver::NAME . '.connection');

        try {
            $broadcaster = $broadcasting->connection($connection);
        } catch (Throwable $exception) {
            // E.g. no credentials on CI; must not prevent the application from booting
            /** @var ExceptionHandler $handler */
            $handler = $this->container->make(ExceptionHandler::class);
            $handler->report($exception);

            return;
        }

        $broadcaster->channel(
            BroadcastDriver::CHANNEL_PREFIX . '{id}',
            function (Authenticatable $user, string $id): bool {
                $driver = $this->driver(BroadcastDriver::NAME);

                return $driver instanceof BroadcastDriver && $driver->canJoin($user, $id);
            },
            ['guards' => array_values(array_unique($guards))],
        );
    }

    protected function createSseDriver(): SseDriver
    {
        /** @var array<string,int|numeric-string|null> $config Strings if set via `env()` */
        $config = $this->config->get('graphql.subscriptions.drivers.sse', []);

        $maxDuration = \array_key_exists('max_duration', $config) ? $config['max_duration'] : 300;

        return $this->container->make(SseDriver::class, [
            'cache' => $this->cache(),
            'pollInterval' => (int) ($config['poll_interval'] ?? 500),
            'keepAlive' => (int) ($config['keep_alive'] ?? 12),
            'maxDuration' => null === $maxDuration ? null : (int) $maxDuration,
        ]);
    }

    protected function createBroadcastDriver(): BroadcastDriver
    {
        /** @var array{connection?: string|null, queue_connection?: string|null, queue?: string|null, ttl?: int|numeric-string, encrypted?: bool} $config */
        $config = $this->config->get('graphql.subscriptions.drivers.' . BroadcastDriver::NAME, []);

        return $this->container->make(BroadcastDriver::class, [
            'cache' => $this->cache(),
            'connection' => $config['connection'] ?? null,
            'queueConnection' => $config['queue_connection'] ?? null,
            'queue' => $config['queue'] ?? null,
            'ttl' => (int) ($config['ttl'] ?? 86400),
            'encrypted' => $config['encrypted'] ?? false,
        ]);
    }

    private function cache(): Repository
    {
        /** @var string|null $store */
        $store = $this->config->get('graphql.subscriptions.cache_store');

        /** @var Repository $cache */
        $cache = $this->container->make(CacheFactory::class)->store($store);

        if (!$cache->getStore() instanceof LockProvider) {
            throw new RuntimeException('The cache store used for GraphQL subscriptions must support locks');
        }

        return $cache;
    }

    /**
     * @return list<string>
     */
    private function usedDrivers(): array
    {
        $drivers = array_map($this->driverNameForSchema(...), $this->schemaNames());

        return array_values(array_diff(array_unique($drivers), [self::NULL_DRIVER]));
    }

    private function driverNameForSchema(string $schemaName): string
    {
        try {
            /** @var string|null $driver */
            $driver = GraphQL::getNormalizedSchemaConfiguration($schemaName)['subscription_driver'] ?? null;
        } catch (SchemaNotFound) {
            // Schemas can also be added at runtime
            $driver = null;
        }

        return $driver ?? $this->getDefaultDriver();
    }

    /**
     * @return list<string> Names of the schemas which have subscriptions
     */
    private function schemaNames(): array
    {
        $added = array_filter(
            $this->container->make(GraphQL::class)->getSchemas(),
            static fn (Schema $schema): bool => null !== $schema->getSubscriptionType(),
        );

        return array_values(array_unique([
            ...$this->configuredSchemas(),
            ...array_map(strval(...), array_keys($added)),
        ]));
    }

    /**
     * @return list<string>
     */
    private function configuredSchemas(): array
    {
        $schemas = array_filter(
            GraphQL::getNormalizedSchemasConfiguration(),
            static fn (array $schema): bool => !empty($schema['subscription']),
        );

        return array_map(strval(...), array_keys($schemas));
    }
}
