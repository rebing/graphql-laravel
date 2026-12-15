<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support\ExecutionMiddleware;

use Closure;
use GraphQL\Executor\ExecutionResult;
use GraphQL\Language\Printer;
use GraphQL\Type\Schema;
use GraphQL\Utils\AST;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Rebing\GraphQL\Support\OperationParams;
use Rebing\GraphQL\Support\Subscriptions\SubscriptionAccepted;
use Rebing\GraphQL\Support\Subscriptions\SubscriptionEvent;
use Rebing\GraphQL\Support\Subscriptions\SubscriptionManager;
use Rebing\GraphQL\Support\Subscriptions\SubscriptionOperation;

/**
 * Establishes a subscription once its resolver has accepted it.
 *
 * This middleware is added via \Rebing\GraphQL\GraphQL::executionMiddleware if a driver is used
 */
class SubscriptionExecutionMiddleware extends AbstractExecutionMiddleware
{
    public function __construct(
        private readonly SubscriptionManager $subscriptions,
        private readonly AuthFactory $auth,
    ) {
    }

    public function handle(string $schemaName, Schema $schema, OperationParams $params, $rootValue, $contextValue, Closure $next): ExecutionResult
    {
        /** @var ExecutionResult $result */
        $result = $next($schemaName, $schema, $params, $rootValue, $contextValue);

        if ($rootValue instanceof SubscriptionEvent || !$result->errors) {
            return $result;
        }

        foreach ($result->errors as $error) {
            $accepted = $error->getPrevious();

            if ($accepted instanceof SubscriptionAccepted) {
                return $this->subscribe($schemaName, $params, $accepted);
            }
        }

        // As per specs this is a "request error": there must be no `data`
        if ([null] === array_values($result->data ?? []) &&
            'subscription' === AST::getOperationAST($params->getParsedQuery(), $params->operation)?->operation) {
            $result->data = null;
        }

        return $result;
    }

    private function subscribe(string $schemaName, OperationParams $params, SubscriptionAccepted $accepted): ExecutionResult
    {
        // The default may have been changed by a middleware like `auth:sanctum`
        $guard = $this->subscriptions->guardForSchema($schemaName) ?? $this->auth->getDefaultDriver();

        return $this->subscriptions->driverForSchema($schemaName)->subscribe(new SubscriptionOperation(
            $schemaName,
            $params->query ?? Printer::doPrint($params->getParsedQuery()),
            $params->variables,
            $params->operation,
            $this->auth->guard($guard)->user(),
            $guard,
            $accepted->topic,
            $accepted->context,
        ));
    }
}
