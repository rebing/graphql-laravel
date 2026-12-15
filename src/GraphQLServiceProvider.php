<?php

declare(strict_types = 1);
namespace Rebing\GraphQL;

use GraphQL\Validator\DocumentValidator;
use GraphQL\Validator\Rules\DisableIntrospection;
use GraphQL\Validator\Rules\QueryComplexity;
use GraphQL\Validator\Rules\QueryDepth;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use Rebing\GraphQL\Console\EnumMakeCommand;
use Rebing\GraphQL\Console\ExecutionMiddlewareMakeCommand;
use Rebing\GraphQL\Console\FieldMakeCommand;
use Rebing\GraphQL\Console\InputMakeCommand;
use Rebing\GraphQL\Console\InterfaceMakeCommand;
use Rebing\GraphQL\Console\MiddlewareMakeCommand;
use Rebing\GraphQL\Console\MutationMakeCommand;
use Rebing\GraphQL\Console\QueryMakeCommand;
use Rebing\GraphQL\Console\ScalarMakeCommand;
use Rebing\GraphQL\Console\SchemaConfigMakeCommand;
use Rebing\GraphQL\Console\SubscriptionMakeCommand;
use Rebing\GraphQL\Console\TypeMakeCommand;
use Rebing\GraphQL\Console\UnionMakeCommand;
use Rebing\GraphQL\Support\Subscriptions\SubscriptionManager;
use Rebing\GraphQL\Support\Tracing\TracingManager;
use Rebing\GraphQL\Support\Tracing\TracingResolverMiddleware;

class GraphQLServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->bootPublishes();

        $this->bootRouter();
    }

    /**
     * Bootstrap router.
     */
    protected function bootRouter(): void
    {
        $this->loadRoutesFrom(__DIR__ . '/routes.php');
    }

    /**
     * Bootstrap publishes.
     */
    protected function bootPublishes(): void
    {
        $configPath = __DIR__ . '/../config';

        $this->mergeConfigFrom($configPath . '/config.php', 'graphql');

        $this->publishes([
            $configPath . '/config.php' => $this->app->configPath() . '/graphql.php',
        ], 'config');
    }

    /**
     * Add types from config.
     */
    protected function bootTypes(GraphQL $graphQL): void
    {
        $configTypes = $graphQL->getConfigRepository()->get('graphql.types', []);
        $graphQL->addTypes($configTypes);
    }

    /**
     * Configure security from config.
     */
    protected function applySecurityRules(Repository $config): void
    {
        $maxQueryComplexity = $config->get('graphql.security.query_max_complexity');

        if (null !== $maxQueryComplexity) {
            /** @var QueryComplexity $queryComplexity */
            $queryComplexity = DocumentValidator::getRule(QueryComplexity::class);
            $queryComplexity->setMaxQueryComplexity($maxQueryComplexity);
        }

        $maxQueryDepth = $config->get('graphql.security.query_max_depth');

        if (null !== $maxQueryDepth) {
            /** @var QueryDepth $queryDepth */
            $queryDepth = DocumentValidator::getRule(QueryDepth::class);
            $queryDepth->setMaxQueryDepth($maxQueryDepth);
        }

        $disableIntrospection = $config->get('graphql.security.disable_introspection');

        if (true === $disableIntrospection) {
            /** @var DisableIntrospection $disableIntrospection */
            $disableIntrospection = DocumentValidator::getRule(DisableIntrospection::class);
            $disableIntrospection->setEnabled(DisableIntrospection::ENABLED);
        }
    }

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->registerGraphQL();

        if ($this->app->runningInConsole()) {
            $this->registerConsole();
        }
    }

    public function registerGraphQL(): void
    {
        $this->app->singleton(GraphQL::class, function (Container $app): GraphQL {
            $config = $app->make(Repository::class);

            $graphql = new GraphQL($app, $config);

            $this->applySecurityRules($config);

            return $graphql;
        });
        $this->app->alias(GraphQL::class, 'graphql');

        $this->registerTracing();
        $this->registerSubscriptions();

        $this->app->afterResolving(GraphQL::class, function (GraphQL $graphQL): void {
            $this->bootTypes($graphQL);
            $this->bootTracing($graphQL);
        });
    }

    /**
     * Register the TracingManager singleton.
     */
    protected function registerTracing(): void
    {
        $this->app->singleton(TracingManager::class);
    }

    protected function registerSubscriptions(): void
    {
        $this->app->singleton(SubscriptionManager::class);

        // Lets clients authorize the private channels of their subscriptions via
        // Laravel's regular broadcasting authorization endpoint
        $this->callAfterResolving(BroadcastManager::class, function (BroadcastManager $broadcasting, Container $app): void {
            $app->make(SubscriptionManager::class)->registerChannels($broadcasting);
        });
    }

    /**
     * Register tracing resolver middleware when any schema has field tracing enabled.
     */
    protected function bootTracing(GraphQL $graphQL): void
    {
        /** @var TracingManager $tracingManager */
        $tracingManager = $this->app->make(TracingManager::class);

        if ($tracingManager->hasAnyFieldTracing()) {
            $graphQL->prependGlobalResolverMiddleware(new TracingResolverMiddleware);
        }
    }

    /**
     * Register console commands.
     */
    public function registerConsole(): void
    {
        $this->commands([
            EnumMakeCommand::class,
            FieldMakeCommand::class,
            InputMakeCommand::class,
            ExecutionMiddlewareMakeCommand::class,
            InterfaceMakeCommand::class,
            MiddlewareMakeCommand::class,
            MutationMakeCommand::class,
            QueryMakeCommand::class,
            ScalarMakeCommand::class,
            SchemaConfigMakeCommand::class,
            SubscriptionMakeCommand::class,
            TypeMakeCommand::class,
            UnionMakeCommand::class,
        ]);
    }
}
