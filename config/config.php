<?php

declare(strict_types = 1);

use Illuminate\Support\Str;

return [
    'route' => [
        // The prefix for routes; do NOT use a leading slash!
        'prefix' => 'graphql',

        // The controller/method to use in GraphQL request.
        // Also supported array syntax: `[\Rebing\GraphQL\GraphQLController::class, 'query']`
        'controller' => Rebing\GraphQL\GraphQLController::class . '@query',

        // Any middleware for the graphql route group
        // This middleware will apply to all schemas
        //
        // To protect against CSRF when using cookie/session authentication,
        // add the CsrfGuard middleware:
        //
        // \Rebing\GraphQL\Support\Middleware\CsrfGuard::class,
        //
        // Or with custom options (e.g. permissive mode for mixed browser/API clients):
        //
        // \Rebing\GraphQL\Support\Middleware\CsrfGuard::using(strictWhenAmbiguous: false),
        //
        'middleware' => [],

        // Additional route group attributes
        //
        // Example:
        //
        // 'group_attributes' => ['guard' => 'api']
        //
        'group_attributes' => [],
    ],

    // The name of the default schema
    // Used when the route group is directly accessed
    'default_schema' => 'default',

    'batching' => [
        // Whether to support GraphQL batching or not.
        // See e.g. https://www.apollographql.com/blog/batching-client-graphql-queries-a685f5bcd41b/
        // for pro and con
        'enable' => false,

        // Maximum number of operations allowed in a single batched request.
        // This limits DoS amplification by preventing an attacker from sending
        // thousands of operations in one HTTP request. Set to null for no limit.
        'max_batch_size' => 10,
    ],

    // The schemas for query and/or mutation. It expects an array of schemas to provide
    // both the 'query' fields and the 'mutation' fields.
    //
    // You can also provide a middleware that will only apply to the given schema
    //
    // Example:
    //
    //  'schemas' => [
    //      'default' => [
    //          'controller' => MyController::class . '@method',
    //          'query' => [
    //              App\GraphQL\Queries\UsersQuery::class,
    //          ],
    //          'mutation' => [
    //
    //          ]
    //      ],
    //      'user' => [
    //          'query' => [
    //              App\GraphQL\Queries\ProfileQuery::class,
    //          ],
    //          'mutation' => [
    //
    //          ],
    //          'middleware' => ['auth'],
    //      ],
    //      'user/me' => [
    //          'query' => [
    //              App\GraphQL\Queries\MyProfileQuery::class,
    //          ],
    //          'mutation' => [
    //
    //          ],
    //          'middleware' => ['auth'],
    //      ],
    //  ]
    //
    'schemas' => [
        'default' => [
            'query' => [
                // ExampleQuery::class,
            ],
            'mutation' => [
                // ExampleMutation::class,
            ],
            // The types only available in this schema
            'types' => [
                // ExampleType::class,
            ],

            // Laravel HTTP middleware applied to this schema's route.
            // Overrides the global route.middleware when set (non-null).
            //
            // Example with CSRF protection (recommended for session-authenticated schemas):
            // 'middleware' => [\Rebing\GraphQL\Support\Middleware\CsrfGuard::class],
            'middleware' => null,

            // Which HTTP methods to support; must be given in UPPERCASE!
            // GET requests are disabled by default to reduce CSRF attack surface
            // and prevent sensitive query data from appearing in server logs and
            // browser history.
            'method' => ['POST'],

            // An array of middlewares, overrides the global ones
            'execution_middleware' => null,

            // Per-schema tracing override (optional).
            // Set to false to disable, or an array to override the global tracing config.
            // Example: 'tracing' => ['field_tracing' => true],
            // Example: 'tracing' => false,

            // Route attributes applied when generating the HTTP route for this schema
            // Example:
            // 'route_attributes' => [
            //     'domain' => 'api.example.com',
            // ]
            'route_attributes' => [],
        ],
    ],

    // The global types available to all schemas.
    // You can then access it from the facade like this: GraphQL::type('user')
    //
    // Example:
    //
    // 'types' => [
    //     App\GraphQL\Types\UserType::class
    // ]
    //
    'types' => [
        // ExampleType::class,
        // ExampleRelationType::class,
        // \Rebing\GraphQL\Support\UploadType::class,
    ],

    // This callable will be passed the Error object for each errors GraphQL catch.
    // The method should return an array representing the error.
    // Typically:
    // [
    //     'message' => '',
    //     'locations' => []
    // ]
    'error_formatter' => [Rebing\GraphQL\GraphQL::class, 'formatError'],

    /*
     * Custom Error Handling
     *
     * Expected handler signature is: function (array $errors, callable $formatter): array
     *
     * The default handler will pass exceptions to laravel Error Handling mechanism
     */
    'errors_handler' => [Rebing\GraphQL\GraphQL::class, 'handleErrors'],

    /*
     * Options to limit the query complexity and depth. See the doc
     * @ https://webonyx.github.io/graphql-php/security
     * for details.
     *
     * It is highly recommended to have limits to prevent denial-of-service
     * attacks via deeply nested or overly complex queries.
     */
    'security' => [
        'query_max_complexity' => 500,
        'query_max_depth' => 13,
        'disable_introspection' => env('GRAPHQL_DISABLE_INTROSPECTION', true),
    ],

    /*
     * Tracing / observability
     *
     * When a driver is set, GraphQL operations are instrumented with timing data.
     * The built-in OpenTelemetryTracingDriver emits spans via the OpenTelemetry
     * API following the GraphQL semantic conventions. Requires the
     * `open-telemetry/api` package (install separately).
     *
     * You can also implement the TracingDriver interface to create a custom driver.
     *
     * Set `driver` to null to disable tracing entirely (the default).
     *
     * This global config applies to all schemas by default. Individual schemas
     * can override tracing by adding a `tracing` key to their schema config:
     *
     *   - `'tracing' => false`           — disable tracing for this schema
     *   - `'tracing' => ['driver' => ..]` — full override, deep-merged over global
     *
     * See the README for detailed per-schema tracing examples.
     */
    'tracing' => [
        // The tracing driver class, or null to disable.
        // Example: \Rebing\GraphQL\Support\Tracing\OpenTelemetryTracingDriver::class
        'driver' => null,

        // Enable per-field resolver tracing (opt-in).
        // When true, each field resolution is individually instrumented.
        // This produces high-cardinality data and should only be used for debugging.
        'field_tracing' => false,

        // Driver-specific options
        'driver_options' => [
            // OpenTelemetryTracingDriver: include the GraphQL document (query string) in spans.
            // The document may contain sensitive data; disabled by default.
            'include_document' => false,
        ],
    ],

    /*
     * You can define your own pagination type.
     * Reference \Rebing\GraphQL\Support\PaginationType::class
     */
    'pagination_type' => Rebing\GraphQL\Support\PaginationType::class,

    /*
     * You can define your own simple pagination type.
     * Reference \Rebing\GraphQL\Support\SimplePaginationType::class
     */
    'simple_pagination_type' => Rebing\GraphQL\Support\SimplePaginationType::class,

    /*
     * You can define your own cursor pagination type.
     * Reference Rebing\GraphQL\Support\CursorPaginationType::class
     */
    'cursor_pagination_type' => Rebing\GraphQL\Support\CursorPaginationType::class,

    /*
     * Overrides the default field resolver
     * See http://webonyx.github.io/graphql-php/data-fetching/#default-field-resolver
     *
     * Example:
     *
     * ```php
     * 'defaultFieldResolver' => function ($root, $args, $context, $info) {
     * },
     * ```
     * or
     * ```php
     * 'defaultFieldResolver' => [SomeKlass::class, 'someMethod'],
     * ```
     */
    'defaultFieldResolver' => null,

    /*
     * Any headers that will be added to the response returned by the default controller
     */
    'headers' => [],

    /*
     * Any JSON encoding options when returning a response from the default controller
     * See http://php.net/manual/function.json-encode.php for the full list of options
     */
    'json_encoding_options' => 0,

    /*
     * Automatic Persisted Queries (APQ)
     * See https://www.apollographql.com/docs/apollo-server/performance/apq/
     *
     * Note 1: this requires the `AutomaticPersistedQueriesMiddleware` being enabled
     *
     * Note 2: even if APQ is disabled per configuration and, according to the "APQ specs" (see above),
     *         to return a correct response in case it's not enabled, the middleware needs to be active.
     *         Of course if you know you do not have a need for APQ, feel free to remove the middleware completely.
     */
    'apq' => [
        // Enable/Disable APQ - See https://www.apollographql.com/docs/apollo-server/performance/apq/#disabling-apq
        'enable' => env('GRAPHQL_APQ_ENABLE', false),

        // The cache driver used for APQ
        'cache_driver' => env('GRAPHQL_APQ_CACHE_DRIVER', env('CACHE_STORE', 'database')),

        // The cache prefix
        'cache_prefix' => env('CACHE_PREFIX', Str::slug((string) env('APP_NAME', 'laravel')) . '-cache-') . ':graphql.apq',

        // The cache ttl in seconds - See https://www.apollographql.com/docs/apollo-server/performance/apq/#adjusting-cache-time-to-live-ttl
        'cache_ttl' => 300,
    ],

    /*
     * Subscriptions: how events are delivered to the subscribers.
     *
     * Only applies to fields extending `Rebing\GraphQL\Support\Subscription`.
     * A schema can select another driver via its own `subscription_driver` key.
     */
    'subscriptions' => [
        // `null` executes subscriptions once, like queries, without delivering any event.
        // Choose `sse` or `broadcast` to deliver them.
        'driver' => env('GRAPHQL_SUBSCRIPTION_DRIVER', 'null'),

        // The cache store used to share events and subscribers between processes.
        // It must be reachable by all of them (i.e. not `array`) and support locks.
        'cache_store' => env('GRAPHQL_SUBSCRIPTION_CACHE_STORE'),

        'drivers' => [
            // Server-Sent Events, following the "distinct connections mode" of
            // https://github.com/enisdenjo/graphql-sse/blob/master/PROTOCOL.md
            //
            // Note: every subscriber occupies a PHP worker while connected!
            'sse' => [
                // Milliseconds between two checks for new events
                'poll_interval' => 500,

                // Seconds without any output after which a keep-alive is sent
                'keep_alive' => 12,

                // Seconds after which the connection is closed to free the worker;
                // clients are expected to reconnect. `null` for no limit.
                'max_duration' => 300,
            ],

            // Laravel broadcasting, e.g. with Reverb
            'broadcast' => [
                // The connection from `config/broadcasting.php`; `null` for the default one
                'connection' => null,

                // The queue used to execute the subscriptions; `null` for the defaults
                'queue_connection' => null,
                'queue' => null,

                // Seconds after which a subscription without any event expires
                'ttl' => 86400,

                // End-to-end encrypt the channels of authenticated users. Requires an
                // encryption key for the connection, see the Laravel documentation.
                'encrypted' => false,
            ],
        ],
    ],

    /*
     * Execution middlewares
     */
    'execution_middleware' => [
        Rebing\GraphQL\Support\ExecutionMiddleware\ValidateOperationParamsMiddleware::class,
        // AutomaticPersistedQueriesMiddleware listed even if APQ is disabled, see the docs for the `'apq'` configuration
        Rebing\GraphQL\Support\ExecutionMiddleware\AutomaticPersistedQueriesMiddleware::class,
        // Reject non-`query` operations (mutations, subscriptions) submitted via GET.
        // When used together with `AutomaticPersistedQueriesMiddleware`, list this
        // entry AFTER it (as below): APQ materialises the query body from cache,
        // and running this middleware first would fail APQ-only requests with a
        // "No GraphQL query available" error.
        // \Rebing\GraphQL\Support\ExecutionMiddleware\ReadOnlyOperationMiddleware::class,
        Rebing\GraphQL\Support\ExecutionMiddleware\AddAuthUserContextValueMiddleware::class,
        // \Rebing\GraphQL\Support\ExecutionMiddleware\UnusedVariablesMiddleware::class,
    ],

    /*
     * Globally registered ResolverMiddleware
     */
    'resolver_middleware_append' => null,
];
