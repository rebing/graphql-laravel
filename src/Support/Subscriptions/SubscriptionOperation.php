<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support\Subscriptions;

use GraphQL\Executor\ExecutionResult;
use GraphQL\Server\OperationParams as BaseOperationParams;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Queue\SerializesModels;
use Rebing\GraphQL\GraphQL;
use Rebing\GraphQL\Support\OperationParams;

/**
 * Everything required to execute the operation of a subscriber for an event.
 */
class SubscriptionOperation
{
    use SerializesModels;

    /**
     * @param array<string,mixed>|null $variables
     * @param string $guard The guard `$user` was authenticated with
     * @param mixed $context The context value as seen by the resolver when subscribing
     */
    public function __construct(
        public string $schemaName,
        public string $query,
        public ?array $variables,
        public ?string $operationName,
        public ?Authenticatable $user,
        public string $guard,
        public string $topic,
        public mixed $context,
    ) {
    }

    public function execute(GraphQL $graphql, SubscriptionEvent $event): ExecutionResult
    {
        $params = new BaseOperationParams;
        $params->query = $this->query;
        $params->variables = $this->variables;
        $params->operation = $this->operationName;
        $params->originalInput = [];
        $params->readOnly = false;

        return $graphql->executeOperation($this->schemaName, new OperationParams($params), $event, $this->context);
    }
}
