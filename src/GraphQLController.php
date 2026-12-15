<?php

declare(strict_types = 1);
namespace Rebing\GraphQL;

use GraphQL\Server\OperationParams as BaseOperationParams;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Laragraph\Utils\RequestParser;
use Rebing\GraphQL\Support\OperationParams;
use Rebing\GraphQL\Support\Subscriptions\EventStream;
use Rebing\GraphQL\Support\Subscriptions\SubscriptionManager;
use Symfony\Component\HttpFoundation\StreamedResponse;

class GraphQLController extends Controller
{
    public function query(Request $request, RequestParser $parser, Repository $config, GraphQL $graphql): JsonResponse|StreamedResponse
    {
        $routePrefix = $config->get('graphql.route.prefix', 'graphql');
        $schemaName = $this->findSchemaNameInRequest($request, "/$routePrefix") ?: $config->get('graphql.default_schema', 'default');

        $operations = $parser->parseRequest($request);

        $headers = $config->get('graphql.headers', []);
        $jsonOptions = $config->get('graphql.json_encoding_options', 0);

        $isBatch = \is_array($operations);

        $supportsBatching = $config->get('graphql.batching.enable', false);

        if ($isBatch) {
            if (!$supportsBatching) {
                $data = $this->createBatchingNotSupportedResponse($request->input());

                return response()->json($data, 200, $headers, $jsonOptions);
            }

            /** @var int|null $maxBatchSize */
            $maxBatchSize = $config->get('graphql.batching.max_batch_size', 10);

            if (null !== $maxBatchSize && \count($operations) > $maxBatchSize) {
                $operationCount = \count($operations);
                $message = "Batch of $operationCount exceeds the maximum of $maxBatchSize " . (1 === $maxBatchSize ? 'operation' : 'operations');

                $data = array_fill(0, $operationCount, [
                    'errors' => [
                        [
                            'message' => $message,
                        ],
                    ],
                ]);

                return response()->json($data, 200, $headers, $jsonOptions);
            }
        }

        if (!$isBatch && EventStream::isAcceptedBy($request) && $graphql->schema($schemaName)->getSubscriptionType() &&
            app(SubscriptionManager::class)->isEnabledForSchema($schemaName)) {
            $result = $graphql->executeOperation($schemaName, new OperationParams($operations));

            if ($result instanceof EventStream || EventStream::isPreferredBy($request)) {
                return EventStream::toResponse($result, $headers, $jsonOptions);
            }

            return response()->json($result->toArray(), 200, $headers, $jsonOptions);
        }

        $data = Helpers::applyEach(
            function (BaseOperationParams $baseOperationParams) use ($schemaName, $graphql): array {
                $operationParams = new OperationParams($baseOperationParams);

                return $graphql->execute($schemaName, $operationParams);
            },
            $operations,
        );

        return response()->json($data, 200, $headers, $jsonOptions);
    }

    /**
     * In case batching is not supported, send an error back for each batch
     * (with a hardcoded limit of 100).
     *
     * The returned format still matches the GraphQL specs
     *
     * @param array<string,mixed> $input
     * @return array<array{errors:array<array{message:string}>}>
     */
    protected function createBatchingNotSupportedResponse(array $input): array
    {
        $count = min(\count($input), 100);

        $data = [];

        for ($i = 0; $i < $count; $i++) {
            $data[] = [
                'errors' => [
                    [
                        'message' => 'Batch request received but batching is not supported',
                    ],
                ],
            ];
        }

        return $data;
    }

    protected function findSchemaNameInRequest(Request $request, string $routePrefix): ?string
    {
        // Decode the same way the router does when matching, so a percent-encoded
        // segment such as /graphql/%64efault resolves to the schema whose route matched.
        $path = rawurldecode($request->getPathInfo());

        if (!Str::startsWith($path, $routePrefix)) {
            return null;
        }

        return trim(Str::after($path, $routePrefix), '/');
    }
}
