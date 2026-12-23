<?php

declare(strict_types = 1);
namespace Rebing\GraphQL;

use Exception;
use GraphQL\Error\DebugFlag;
use GraphQL\Error\Error;
use GraphQL\Error\FormattedError;
use GraphQL\Executor\ExecutionResult;
use GraphQL\Server\Exception\GetMethodSupportsOnlyQueryOperation;
use GraphQL\Server\OperationParams as BaseOperationParams;
use GraphQL\Type\Definition\Directive;
use GraphQL\Type\Definition\NonNull;
use GraphQL\Type\Definition\NullableType;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Traits\Macroable;
use Illuminate\Validation\ValidationException;
use Rebing\GraphQL\Error\AuthorizationError;
use Rebing\GraphQL\Error\ProvidesErrorCategory;
use Rebing\GraphQL\Error\ValidationError;
use Rebing\GraphQL\Exception\SchemaNotFound;
use Rebing\GraphQL\Exception\TypeNotFound;
use Rebing\GraphQL\Support\Contracts\ConfigConvertible;
use Rebing\GraphQL\Support\Contracts\TypeConvertible;
use Rebing\GraphQL\Support\CursorPaginationType;
use Rebing\GraphQL\Support\ExecutionMiddleware\GraphqlExecutionMiddleware;
use Rebing\GraphQL\Support\ExecutionMiddleware\TracingExecutionMiddleware;
use Rebing\GraphQL\Support\Field;
use Rebing\GraphQL\Support\OperationParams;
use Rebing\GraphQL\Support\PaginationType;
use Rebing\GraphQL\Support\SimplePaginationType;
use Rebing\GraphQL\Support\Tracing\TracingManager;
use WeakMap;

class GraphQL
{
    use Macroable;

    /** @var Container */
    protected $app;

    /** @var array<string,Schema> */
    protected $schemas = [];

    /**
     * Maps GraphQL type names to their class name.
     *
     * @var array<string,object|string>
     */
    protected $types = [];

    /**
     * These middleware are executed before all resolve methods
     *
     * @var list<object|class-string>
     */
    protected $globalResolverMiddlewares = [];

    /**
     * Middleware prepended to the resolver pipeline (before per-field and global appended middleware).
     *
     * Used by the tracing system to unwrap the context scope before any
     * other resolver middleware sees it.
     *
     * @var list<object|class-string>
     */
    protected $prependedGlobalResolverMiddlewares = [];

    /** @var Type[] */
    protected $typesInstances = [];

    /**
     * Types registered outside of building a schema, i.e. available to all schemas.
     *
     * @var array<string,object|string>
     */
    private array $sharedTypes = [];

    /** The schema `$types` and `$typesInstances` currently belong to. */
    private ?Schema $activeSchema = null;

    private ?Schema $executingSchema = null;

    /**
     * `$types` and `$typesInstances` of the schemas which are currently not active.
     *
     * @var WeakMap<Schema,array{array<string,object|string>,Type[]}>|null
     */
    private ?WeakMap $inactiveTypes = null;

    /** @var Repository */
    protected $config;

    public function __construct(Container $app, Repository $config)
    {
        $this->app = $app;
        $this->config = $config;
    }

    public function schema(?string $schemaName = null): Schema
    {
        /** @var string $schemaName */
        $schemaName = $schemaName ?? $this->config->get('graphql.default_schema', 'default');

        try {
            return $this->loadSchema($schemaName);
        } finally {
            // Only fetching a schema must not affect the operation being executed
            if ($this->executingSchema) {
                $this->activateSchema($this->executingSchema);
            }
        }
    }

    private function loadSchema(string $schemaName): Schema
    {
        if (isset($this->schemas[$schemaName])) {
            $this->activateSchema($this->schemas[$schemaName]);

            return $this->schemas[$schemaName];
        }

        $this->activateSchema(null);
        $this->clearTypeInstances();
        $this->types = $sharedTypes = $this->sharedTypes;

        $schemaConfig = static::getNormalizedSchemaConfiguration($schemaName);

        try {
            $schema = $this->buildSchemaFromConfig($schemaConfig);
        } finally {
            // Types added by the schema are its own
            $this->sharedTypes = $sharedTypes;
        }

        $this->addSchema($schemaName, $schema);
        $this->activeSchema = $schema;

        return $schema;
    }

    /**
     * Types are loaded lazily, i.e. also while executing an operation, and a
     * schema must always be served the same type instances. Thus, when switching
     * between schemas within the same process, each one gets its own back.
     */
    private function activateSchema(?Schema $schema): void
    {
        if ($schema === $this->activeSchema) {
            return;
        }

        if ($this->activeSchema) {
            $this->inactiveTypes ??= new WeakMap;
            $this->inactiveTypes[$this->activeSchema] = [$this->types, $this->typesInstances];
        }

        // A schema added via `addSchema()` starts with the current types
        if ($schema && isset($this->inactiveTypes[$schema])) {
            [$types, $this->typesInstances] = $this->inactiveTypes[$schema];
            // Include shared types registered meanwhile
            $this->types = array_replace($this->sharedTypes, $types);
        }

        $this->activeSchema = $schema;
    }

    /**
     * @param array<string,mixed>|null $variables Optional GraphQL input variables for your query/mutation
     * @param array<string,mixed> $opts Additional options, like 'schema', 'context' or 'operationName'
     * @return array<string,mixed>
     */
    public function query(string $query, ?array $variables = null, array $opts = []): array
    {
        $result = $this->queryAndReturnResult($query, $variables, $opts);

        return $this->decorateExecutionResult($result)->toArray();
    }

    /**
     * @param array<string,mixed>|null $variables Optional GraphQL input variables for your query/mutation
     * @param array<string,mixed> $opts Additional options, like 'schema', 'context' or 'operationName'
     */
    public function queryAndReturnResult(string $query, ?array $variables = null, array $opts = []): ExecutionResult
    {
        $context = $opts['context'] ?? null;
        /** @var string $schemaName */
        $schemaName = $opts['schema'] ?? $this->config->get('graphql.default_schema', 'default');
        $operationName = $opts['operationName'] ?? null;
        $rootValue = $opts['rootValue'] ?? null;

        $schema = $this->schema($schemaName);

        $baseParams = new BaseOperationParams;
        $baseParams->query = $query;
        $baseParams->operation = $operationName;
        $baseParams->variables = $variables;
        $baseParams->originalInput = [];
        $baseParams->readOnly = false;
        $params = new OperationParams($baseParams);

        return $this->executeAndReturnResult($schemaName, $schema, $params, $rootValue, $context);
    }

    /**
     * @param mixed $rootValue
     * @param mixed $contextValue
     * @return array<string,mixed>
     */
    public function execute(string $schemaName, OperationParams $operationParams, $rootValue = null, $contextValue = null): array
    {
        $schema = $this->schema($schemaName);

        $result = $this->executeAndReturnResult($schemaName, $schema, $operationParams, $rootValue, $contextValue);

        return $this->decorateExecutionResult($result)->toArray();
    }

    /**
     * @param mixed $rootValue
     * @param mixed $contextValue
     */
    protected function executeAndReturnResult(string $schemaName, Schema $schema, OperationParams $params, $rootValue = null, $contextValue = null): ExecutionResult
    {
        $outerSchema = $this->executingSchema;
        $this->executingSchema = $schema;
        $this->activateSchema($schema);

        try {
            $middleware = $this->executionMiddleware($schemaName);

            return $this->executeViaMiddleware($middleware, $schemaName, $schema, $params, $rootValue, $contextValue);
        } catch (Error $error) {
            return new ExecutionResult(null, [$error]);
        } finally {
            $this->executingSchema = $outerSchema;

            // A resolver executed an operation against another schema
            if ($outerSchema) {
                $this->activateSchema($outerSchema);
            }
        }
    }

    /**
     * @param list<string> $middleware
     * @param mixed $rootValue
     * @param mixed $contextValue
     */
    protected function executeViaMiddleware(array $middleware, string $schemaName, Schema $schema, OperationParams $params, $rootValue = null, $contextValue = null): ExecutionResult
    {
        /** @var ExecutionResult */
        return $this->app->make(Pipeline::class)
            ->send([$schemaName, $schema, $params, $rootValue, $contextValue])
            ->through($middleware)
            ->via('resolve')
            ->thenReturn();
    }

    /**
     * @return list<class-string>
     */
    protected function executionMiddleware(string $schemaName): array
    {
        $executionMiddleware = $schemaName
            ? $this->config->get("graphql.schemas.$schemaName.execution_middleware")
            : null;

        $middleware = $executionMiddleware ??
            $this->config->get('graphql.execution_middleware') ??
            [];

        // Prepend tracing middleware when any schema has a driver configured
        // so it wraps the entire execution pipeline including validation and
        // the actual GraphQL execution. The middleware itself will skip
        // schemas that have tracing disabled.
        /** @var TracingManager $tracingManager */
        $tracingManager = $this->app->make(TracingManager::class);

        if ($tracingManager->hasAnyTracing()) {
            array_unshift($middleware, TracingExecutionMiddleware::class);
        }

        return $this->appendGraphqlExecutionMiddleware($middleware);
    }

    /**
     * @phpstan-param list<class-string> $middlewares
     * @phpstan-return list<class-string>
     */
    protected function appendGraphqlExecutionMiddleware(array $middlewares): array
    {
        $middlewares[] = GraphqlExecutionMiddleware::class;

        return $middlewares;
    }

    /**
     * @phpstan-param class-string|object $class
     */
    public function appendGlobalResolverMiddleware(object|string $class): void
    {
        $this->globalResolverMiddlewares[] = $class;
    }

    /**
     * Prepend a resolver middleware so it runs before all other resolver
     * middleware (including per-field middleware and appended global middleware).
     *
     * @phpstan-param class-string|object $class
     */
    public function prependGlobalResolverMiddleware(object|string $class): void
    {
        $this->prependedGlobalResolverMiddlewares[] = $class;
    }

    /**
     * @phpstan-return list<object|class-string>
     */
    public function getPrependedGlobalResolverMiddlewares(): array
    {
        return $this->prependedGlobalResolverMiddlewares;
    }

    /**
     * @phpstan-return list<object|class-string>
     */
    public function getGlobalResolverMiddlewares(): array
    {
        /** @var list<class-string|object> $resolverMiddlewares */
        $resolverMiddlewares = $this->config->get('graphql.resolver_middleware_append') ?? [];

        return array_merge($resolverMiddlewares, $this->globalResolverMiddlewares);
    }

    /**
     * @param array<int|string,string> $types
     */
    public function addTypes(array $types): void
    {
        foreach ($types as $name => $type) {
            $this->addType($type, is_numeric($name) ? null : $name);
        }
    }

    /**
     * @param object|string $class
     */
    public function addType($class, ?string $name = null): void
    {
        if (!$name) {
            $type = \is_object($class) ? $class : $this->app->make($class);
            $name = $type->name;
        }

        $this->types[$name] = $this->sharedTypes[$name] = $class;
    }

    /**
     * @phpstan-return (NullableType&Type)|NonNull
     */
    public function type(string $name, bool $fresh = false): Type
    {
        $modifiers = [];

        while (true) {
            if (\Safe\preg_match('/^(.+)!$/', $name, $matches)) {
                $name = $matches[1];
                array_unshift($modifiers, 'nonNull');
            } elseif (\Safe\preg_match('/^\[(.+)]$/', $name, $matches)) {
                $name = $matches[1];
                array_unshift($modifiers, 'listOf');
            } else {
                break;
            }
        }

        /** @var (NullableType&Type)|NonNull $type */
        $type = $this->getType($name, $fresh);

        foreach ($modifiers as $modifier) {
            if ('nonNull' === $modifier) {
                $type = Type::nonNull($type);
            } else {
                $type = Type::listOf($type);
            }
        }

        return $type;
    }

    public function getType(string $name, bool $fresh = false): Type
    {
        $standardTypes = Type::builtInScalars();

        if (\in_array($name, $standardTypes)) {
            return $standardTypes[$name];
        }

        if (!isset($this->types[$name])) {
            $error = "Type $name not found. Check that the config array key for the type matches the name attribute in the type's class.";

            throw new TypeNotFound($error);
        }

        if (!$fresh && isset($this->typesInstances[$name])) {
            return $this->typesInstances[$name];
        }

        $type = $this->types[$name];

        if (!\is_object($type)) {
            $type = $this->app->make($type);
        }

        $instance = $type->toType();
        $this->typesInstances[$name] = $instance;

        return $instance;
    }

    /**
     * @param ObjectType|array<int|string,class-string|array<string,mixed>>|string $type
     * @param array<string,string> $opts
     */
    public function objectType($type, array $opts = []): Type
    {
        // If it's already an ObjectType, just update properties and return it.
        // If it's an array, assume it's an array of fields and build ObjectType
        // from it. Otherwise, build it from a string or an instance.
        if ($type instanceof ObjectType) {
            $objectType = $type;

            foreach ($opts as $key => $value) {
                if (property_exists($objectType, $key)) {
                    $objectType->{$key} = $value;
                }

                if (isset($objectType->config[$key])) {
                    $objectType->config[$key] = $value;
                }
            }
        } elseif (\is_array($type)) {
            $objectType = $this->buildObjectTypeFromFields($type, $opts);
        } else {
            $objectType = $this->buildObjectTypeFromClass($type, $opts);
        }

        return $objectType;
    }

    /**
     * @param ObjectType|string $type
     * @param array<string,string> $opts
     */
    protected function buildObjectTypeFromClass($type, array $opts = []): Type
    {
        if (!\is_object($type)) {
            $type = $this->app->make($type);
        }

        if (!$type instanceof TypeConvertible) {
            throw new TypeNotFound(
                \sprintf(
                    'Unable to convert %s to a GraphQL type, please add/implement the interface %s',
                    \get_class($type),
                    TypeConvertible::class,
                ),
            );
        }

        foreach ($opts as $key => $value) {
            $type->{$key} = $value;
        }

        return $type->toType();
    }

    /**
     * @param array<int|string,class-string|array<string,mixed>|Field> $fields
     * @param array<string,string> $opts
     */
    protected function buildObjectTypeFromFields(array $fields, array $opts = []): ObjectType
    {
        $typeFields = [];

        foreach ($fields as $name => $field) {
            if (\is_string($field)) {
                $field = $this->app->make($field);
            }

            if ($field instanceof Field) {
                $field = $field->toArray();
            }
            $name = is_numeric($name) ? $field['name'] : $name;
            $field['name'] = $name;
            $typeFields[$name] = $field;
        }

        return new ObjectType(array_merge([ // @phpstan-ignore argument.type (dynamic field config array can't be statically verified)
            'fields' => $typeFields,
        ], $opts));
    }

    public function addSchema(string $name, Schema $schema): void
    {
        $this->schemas[$name] = $schema;
    }

    /**
     * @param array<string,mixed> $schemaConfig
     */
    public function buildSchemaFromConfig(array $schemaConfig): Schema
    {
        $schemaQuery = $schemaConfig['query'] ?? [];
        $schemaMutation = $schemaConfig['mutation'] ?? [];
        $schemaSubscription = $schemaConfig['subscription'] ?? [];
        /** @var array<int|string,string> $schemaTypes */
        $schemaTypes = $schemaConfig['types'] ?? [];
        $schemaDirectives = $schemaConfig['directives'] ?? [];

        $this->addTypes($schemaTypes);

        $query = $this->objectType($schemaQuery, [
            'name' => 'Query',
        ]);

        $mutation = $schemaMutation
            ? $this->objectType($schemaMutation, ['name' => 'Mutation'])
            : null;

        $subscription = $schemaSubscription
            ? $this->objectType($schemaSubscription, ['name' => 'Subscription'])
            : null;

        $directives = Directive::builtInDirectives();

        foreach ($schemaDirectives as $class) {
            $directive = $this->app->make($class);
            $directives[$directive->name] = $directive;
        }

        return new Schema([ // @phpstan-ignore argument.type (objectType() always returns ObjectType but is typed as Type)
            'query' => $query,
            'mutation' => $mutation,
            'subscription' => $subscription,
            'directives' => $directives,
            'types' => function () {
                $types = [];

                foreach ($this->getTypes() as $name => $type) {
                    $types[] = $this->type($name);
                }

                return $types;
            },
            'typeLoader' => function ($name) use (
                $query,
                $mutation,
                $subscription
            ) {
                return match ($name) {
                    'Query' => $query,
                    'Mutation' => $mutation,
                    'Subscription' => $subscription,
                    default => $this->type($name),
                };
            },
        ]);
    }

    public function clearType(string $name): void
    {
        if (isset($this->types[$name])) {
            unset($this->types[$name]);
        }

        unset($this->sharedTypes[$name]);

        foreach ($this->inactiveTypes ?? [] as $schema => [$types, $instances]) {
            unset($types[$name]);
            $this->inactiveTypes[$schema] = [$types, $instances];
        }
    }

    public function clearSchema(string $name): void
    {
        if (isset($this->schemas[$name])) {
            unset($this->schemas[$name]);
        }
    }

    public function clearTypes(): void
    {
        $this->types = $this->sharedTypes = [];
        $this->inactiveTypes = null;
    }

    public function clearSchemas(): void
    {
        $this->schemas = [];
    }

    /**
     * @return array<string,object|string>
     */
    public function getTypes(): array
    {
        return $this->types;
    }

    /**
     * @return array<string,Schema>
     */
    public function getSchemas(): array
    {
        return $this->schemas;
    }

    protected function clearTypeInstances(): void
    {
        $this->typesInstances = [];
    }

    public function paginate(string $typeName, ?string $customName = null): Type
    {
        $name = $customName ?: $typeName . 'Pagination';

        if (!isset($this->typesInstances[$name])) {
            $paginationType = $this->config->get('graphql.pagination_type', PaginationType::class);
            $this->wrapType($typeName, $name, $paginationType);
        }

        return $this->typesInstances[$name];
    }

    public function simplePaginate(string $typeName, ?string $customName = null): Type
    {
        $name = $customName ?: $typeName . 'SimplePagination';

        if (!isset($this->typesInstances[$name])) {
            $paginationType = $this->config->get('graphql.simple_pagination_type', SimplePaginationType::class);
            $this->wrapType($typeName, $name, $paginationType);
        }

        return $this->typesInstances[$name];
    }

    public function cursorPaginate(string $typeName, ?string $customName = null): Type
    {
        $name = $customName ?: $typeName . 'CursorPagination';

        if (!isset($this->typesInstances[$name])) {
            $paginationType = $this->config->get('graphql.cursor_pagination_type', CursorPaginationType::class);
            $this->wrapType($typeName, $name, $paginationType);
        }

        return $this->typesInstances[$name];
    }

    /**
     * To add customs result to the query or mutations.
     *
     * @param string $typeName The original type name
     * @param string $customTypeName The new type name
     * @param class-string<Type> $wrapperTypeClass The class to create the new type
     */
    public function wrapType(string $typeName, string $customTypeName, string $wrapperTypeClass): Type
    {
        if (!isset($this->typesInstances[$customTypeName])) {
            $wrapperClass = new $wrapperTypeClass($typeName, $customTypeName);
            $this->typesInstances[$customTypeName] = $wrapperClass;
            $this->types[$customTypeName] = $wrapperClass;
        }

        return $this->typesInstances[$customTypeName];
    }

    /**
     * @return array<string,mixed>
     * @see ExecutionResult::setErrorFormatter
     */
    public static function formatError(Error $e): array
    {
        $debug = Config::get('app.debug') ? (DebugFlag::INCLUDE_DEBUG_MESSAGE | DebugFlag::INCLUDE_TRACE) : DebugFlag::NONE;
        $formatter = FormattedError::prepareFormatter(null, $debug);
        $error = $formatter($e);

        $previous = $e->getPrevious();

        if ($previous) {
            if ($previous instanceof ValidationException) {
                $error['message'] = 'validation';
                $error['extensions'] = [
                    'category' => 'validation',
                    'validation' => $previous->validator->errors()->getMessages(),
                ];
            }

            if ($previous instanceof ValidationError) {
                $error['extensions']['validation'] = $previous->getValidatorMessages()->getMessages();
            }

            if ($previous instanceof ProvidesErrorCategory) {
                $error['extensions']['category'] = $previous->getCategory();
            }
        } elseif ($e instanceof ProvidesErrorCategory) {
            $error['extensions']['category'] = $e->getCategory();
        }

        return $error;
    }

    /**
     * @param Error[] $errors
     * @return Error[]
     */
    public static function handleErrors(array $errors, callable $formatter): array
    {
        /** @var ExceptionHandler $handler */
        $handler = app()->make(ExceptionHandler::class);

        foreach ($errors as $error) {
            // Try to unwrap exception
            $error = $error->getPrevious() ?: $error;

            // Don't report certain GraphQL errors
            if ($error instanceof ValidationError || $error instanceof AuthorizationError) {
                continue;
            }

            // `ReadOnlyOperationMiddleware` raises this RequestError to refuse
            // non-`query` operations submitted via GET. It's an expected client
            // error (analogous to `ValidationError`/`AuthorizationError`) and
            // should not be reported as a server bug.
            if ($error instanceof GetMethodSupportsOnlyQueryOperation) {
                continue;
            }

            if (!$error instanceof Exception) {
                $error = new Exception(
                    $error->getMessage(),
                    $error->getCode(),
                    $error,
                );
            }

            $handler->report($error);
        }

        return array_map($formatter, $errors);
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    public static function getNormalizedSchemasConfiguration(): array
    {
        $schemaConfigs = [];

        /** @var string $schemaName */
        foreach (array_keys(Config::get('graphql.schemas', [])) as $schemaName) {
            $schemaConfigs[$schemaName] = static::getNormalizedSchemaConfiguration($schemaName);
        }

        return $schemaConfigs;
    }

    /**
     * @return array<string,mixed>
     */
    public static function getNormalizedSchemaConfiguration(string $schemaName): array
    {
        $schemas = Config::get('graphql.schemas');

        if (!\array_key_exists($schemaName, $schemas)) {
            throw new SchemaNotFound("No configuration for schema '$schemaName' found");
        }

        $schemaConfig = $schemas[$schemaName];

        if (!\is_string($schemaConfig) && !\is_array($schemaConfig)) {
            throw new SchemaNotFound(
                \sprintf(
                    "Configuration for schema '%s' must be either an array or a class implementing %s, found type %s",
                    $schemaName,
                    ConfigConvertible::class,
                    \gettype($schemaConfig),
                ),
            );
        }

        if (!$schemaConfig) {
            throw new SchemaNotFound("Empty configuration found for schema '$schemaName'");
        }

        if (\is_string($schemaConfig)) {
            if (!class_exists($schemaConfig)) {
                throw new SchemaNotFound("Cannot find class '$schemaConfig' for schema '$schemaName'");
            }

            /** @var ConfigConvertible $instance */
            $instance = app()->make($schemaConfig);

            $schemaConfig = $instance->toConfig();
        }

        return $schemaConfig;
    }

    public function decorateExecutionResult(ExecutionResult $executionResult): ExecutionResult
    {
        $errorFormatter = $this->config->get('graphql.error_formatter', [static::class, 'formatError']);
        $errorsHandler = $this->config->get('graphql.errors_handler', [static::class, 'handleErrors']);

        return $executionResult
            ->setErrorsHandler($errorsHandler)
            ->setErrorFormatter($errorFormatter);
    }

    public function getConfigRepository(): Repository
    {
        return $this->config;
    }
}
