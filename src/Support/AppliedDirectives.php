<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support;

use Closure;
use GraphQL\Executor\Executor;
use GraphQL\Executor\Promise\Adapter\SyncPromise;
use GraphQL\Language\AST\Node;
use GraphQL\Language\DirectiveLocation;
use GraphQL\Type\Definition\CustomScalarType;
use GraphQL\Type\Definition\EnumType;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\HasFieldsType;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\InterfaceType;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\ScalarType;
use GraphQL\Type\Definition\Type as GraphqlType;
use GraphQL\Type\Definition\UnionType;
use GraphQL\Utils\Value;
use InvalidArgumentException;
use Rebing\GraphQL\Support\Contracts\FieldDirective;
use Rebing\GraphQL\Support\Contracts\InputDirective;
use Rebing\GraphQL\Support\Contracts\SchemaDirective;
use Rebing\GraphQL\Support\Contracts\ValueDirective;
use Throwable;

/**
 * Applies the directives used within the definition of a schema.
 *
 * @internal
 *
 * @phpstan-type Applied list<array{Directive,array<string,mixed>}>
 */
final class AppliedDirectives
{
    /** Types which can be created again. Not possible for subclasses, as their constructor is unknown. */
    /** Key of the field config transforming its arguments, named so it can't clash with the keys of users */
    private const TRANSFORM_ARGS = self::class . '::transformArgs';

    private const TYPE_LOCATIONS = [
        ObjectType::class => DirectiveLocation::OBJECT,
        InputObjectType::class => DirectiveLocation::INPUT_OBJECT,
        EnumType::class => DirectiveLocation::ENUM,
        InterfaceType::class => DirectiveLocation::IFACE,
        UnionType::class => DirectiveLocation::UNION,
    ];

    /**
     * @param array<string,mixed> $config
     * @return array{array<string,mixed>,Applied} The extended config and the directives
     */
    public static function apply(array $config, mixed $directives, string $location): array
    {
        $applied = self::resolve($directives, $location);

        foreach ($applied as [$directive, $directiveArgs]) {
            if ($directive instanceof SchemaDirective) {
                $config = $directive->extend($config, $directiveArgs, $location);
            }
        }

        return [$config, $applied];
    }

    /**
     * @param object $definition The class `$type` has been created from
     */
    public static function type(object $definition, GraphqlType $type): GraphqlType
    {
        if ($type instanceof ScalarType) {
            return self::scalar($type);
        }

        $class = $type::class;

        if ($definition instanceof Type && isset(self::TYPE_LOCATIONS[$class])) {
            /** @var EnumType|InputObjectType|InterfaceType|ObjectType|UnionType $type */
            return new $class(self::typeConfig($type, self::TYPE_LOCATIONS[$class])); // @phpstan-ignore argument.type, argument.type, argument.type, argument.type, argument.type (dynamic config can't be statically verified)
        }

        if (!empty($type->config['directives'])) {
            throw new InvalidArgumentException("Directives are not supported by the type $class created by " . $definition::class);
        }

        return $type;
    }

    /**
     * @return array<string,mixed>
     */
    private static function typeConfig(EnumType|InputObjectType|InterfaceType|ObjectType|UnionType $type, string $location): array
    {
        // The properties might have been changed since the type has been created
        $config = [
            'name' => $type->name,
            'description' => $type->description,
            'astNode' => $type->astNode,
            'extensionASTNodes' => $type->extensionASTNodes,
        ] + $type->config;

        if ($type instanceof ObjectType) {
            $config['resolveField'] = $type->resolveFieldFn;
            $config['argsMapper'] = $type->argsMapper;
        } elseif ($type instanceof InputObjectType) {
            $config['isOneOf'] = $type->isOneOf;
        }

        [$config, $applied] = self::apply($config, $config['directives'] ?? [], $location);

        if ($type instanceof InputObjectType) {
            return self::inputObject($config, $applied);
        }

        if ($type instanceof EnumType) {
            $config['values'] = self::map($config['values'] ?? [], static fn (mixed $value): mixed => \is_array($value)
                ? self::apply($value, $value['directives'] ?? [], DirectiveLocation::ENUM_VALUE)[0]
                : $value);
        } elseif (!$type instanceof UnionType) {
            $config['fields'] = self::fields($config['fields'] ?? [], $type instanceof ObjectType ? $applied : []);
        }

        return $config;
    }

    /**
     * Everything defined by a callback is still only created when needed.
     *
     * @param callable|iterable<mixed> $items
     * @param Closure(mixed, int|string): mixed $callback
     * @return array<mixed>|Closure
     */
    private static function map(callable|iterable $items, Closure $callback): array|Closure
    {
        if (\is_callable($items)) {
            return static fn (): array|Closure => self::map($items(), $callback);
        }

        $result = [];

        foreach ($items as $key => $item) {
            $result[$key] = $item instanceof Closure
                ? static fn (): mixed => $callback($item(), $key)
                : $callback($item, $key);
        }

        return $result;
    }

    /**
     * @param callable|iterable<mixed> $fields
     * @param Applied $appliedToType
     * @return array<mixed>|Closure
     */
    public static function fields(callable|iterable $fields, array $appliedToType = []): array|Closure
    {
        return self::map($fields, static fn (mixed $field): mixed => self::field($field, $appliedToType));
    }

    private static function scalar(ScalarType $type): ScalarType
    {
        /** @var array<string,mixed> $config */
        $config = $type->config ?? []; // Not initialized if the scalar does not call the parent constructor

        if (empty($config['directives'])) {
            return $type;
        }

        [$config, $applied] = self::apply([
            'name' => $type->name,
            'description' => $type->description,
            'specifiedByURL' => $type->specifiedByURL ?? null, // Missing in older versions
            'serialize' => $type->serialize(...),
            'parseValue' => $type->parseValue(...),
            'parseLiteral' => $type->parseLiteral(...),
        ] + $config, $config['directives'], DirectiveLocation::SCALAR);

        ['serialize' => $serialize, 'parseValue' => $parseValue, 'parseLiteral' => $parseLiteral] = $config;

        $config['serialize'] = static function (mixed $value) use ($applied, $serialize): mixed {
            $value = $serialize($value);

            foreach ($applied as [$directive, $directiveArgs]) {
                if ($directive instanceof ValueDirective) {
                    $value = $directive->transform($value, $directiveArgs);
                }
            }

            return $value;
        };
        $config['parseValue'] = static fn (mixed $value): mixed => self::transformInput($parseValue($value), $applied);
        $config['parseLiteral'] = static fn (Node $node, ?array $variables = null): mixed => self::transformInput($parseLiteral($node, $variables), $applied);

        return new CustomScalarType($config); // @phpstan-ignore argument.type (dynamic config can't be statically verified)
    }

    /**
     * @param Applied $applied
     */
    public static function transformInput(mixed $value, array $applied): mixed
    {
        foreach ($applied as [$directive, $directiveArgs]) {
            if ($directive instanceof InputDirective) {
                $value = $directive->transformInput($value, $directiveArgs);
            }
        }

        return $value;
    }

    /**
     * @param Applied $applied
     */
    public static function wrapResolver(callable $resolver, array $applied): callable
    {
        foreach ($applied as [$directive, $directiveArgs]) {
            $next = $resolver(...);

            if ($directive instanceof FieldDirective) {
                $resolver = static fn (mixed $root, array $args, mixed $context, ResolveInfo $info): mixed => $directive->handle($directiveArgs, $root, $args, $context, $info, $next);
            } elseif ($directive instanceof ValueDirective) {
                $resolver = static fn (mixed $root, array $args, mixed $context, ResolveInfo $info): mixed => self::transform($next($root, $args, $context, $info), $directive, $directiveArgs);
            }
        }

        return $resolver;
    }

    /**
     * @param array<string,mixed> $directiveArgs
     */
    private static function transform(mixed $value, ValueDirective $directive, array $directiveArgs): mixed
    {
        // Resolvers may also return errors instead of throwing them
        $transform = static fn (mixed $value): mixed => $value instanceof Throwable
            ? $value
            : $directive->transform($value, $directiveArgs);

        return $value instanceof SyncPromise ? $value->then($transform) : $transform($value);
    }

    /**
     * @param iterable<mixed> $args
     * @return array{iterable<mixed>,array<string,Applied>}
     */
    public static function args(iterable $args): array
    {
        $result = $appliedToArgs = [];

        foreach ($args as $key => $arg) {
            if (\is_array($arg) && !empty($arg['directives'])) {
                [$arg, $applied] = self::apply($arg, $arg['directives'], DirectiveLocation::ARGUMENT_DEFINITION);
                $appliedToArgs[$arg['name'] ?? $key] = $applied;
                unset($arg['directives']);
            }

            $result[$key] = $arg;
        }

        return [$result, $appliedToArgs];
    }

    /**
     * Applies the directives of the arguments of nested fields, which are
     * validated before the resolvers of these fields are called.
     *
     * @param array<string,mixed> $plan
     * @return array<string,mixed>
     */
    public static function queryPlan(array $plan, GraphqlType $type): array
    {
        $type = GraphqlType::getNamedType($type);

        if (!$type instanceof HasFieldsType) {
            return $plan;
        }

        foreach ($plan as $name => $selection) {
            $field = $type->findField($name);

            if (!$field) {
                continue;
            }

            $transformArgs = $field->config[self::TRANSFORM_ARGS] ?? null;

            if ($selection['args'] && $transformArgs instanceof Closure) {
                $plan[$name]['args'] = $transformArgs($selection['args']);
            }

            if ($selection['fields']) {
                $plan[$name]['fields'] = self::queryPlan($selection['fields'], $field->getType());
            }
        }

        return $plan;
    }

    /**
     * @param array<string,mixed> $args
     */
    private static function defaultResolver(mixed $root, array $args, mixed $context, ResolveInfo $info): mixed
    {
        $resolver = $info->parentType->resolveFieldFn
            ?? config('graphql.defaultFieldResolver')
            ?? Executor::getDefaultFieldResolver();

        return $resolver($root, $args, $context, $info);
    }

    /**
     * @param Applied $appliedToType
     */
    private static function field(mixed $field, array $appliedToType): mixed
    {
        $config = match (true) {
            $field instanceof FieldDefinition => $field->config,
            $field instanceof GraphqlType => ['type' => $field],
            default => $field,
        };

        if (!\is_array($config)) {
            return $field;
        }

        [$args, $appliedToArgs] = self::args($config['args'] ?? []);

        if ($appliedToArgs) {
            $config['args'] = $args;
            // Also used by `queryPlan()`
            $config[self::TRANSFORM_ARGS] = static fn (array $args): array => self::transformInputs($args, $appliedToArgs);
        }

        [$config, $applied] = self::apply($config, $config['directives'] ?? [], DirectiveLocation::FIELD_DEFINITION);
        $applied = [...$applied, ...$appliedToType];

        if (!$applied && !$appliedToArgs) {
            return $field;
        }

        // Must not be applied again if the field is shared with another type
        unset($config['directives']);

        $resolver = self::wrapResolver($config['resolve'] ?? self::defaultResolver(...), $applied);

        $config['resolve'] = static function (mixed $root, array $args, mixed $context, ResolveInfo $info) use ($appliedToArgs, $resolver): mixed {
            return $resolver($root, self::transformInputs($args, $appliedToArgs), $context, $info);
        };

        return $config;
    }

    /**
     * @param array<string,mixed> $config
     * @param Applied $applied
     * @return array<string,mixed>
     */
    private static function inputObject(array $config, array $applied): array
    {
        $parseValue = $config['parseValue'] ?? null;
        $appliedToFields = [];

        $config['fields'] = self::map($config['fields'] ?? [], static function (mixed $field, int|string $name) use (&$appliedToFields): mixed {
            if (\is_array($field)) {
                [$field, $appliedToFields[$field['name'] ?? $name]] = self::apply($field, $field['directives'] ?? [], DirectiveLocation::INPUT_FIELD_DEFINITION);
            }

            return $field;
        });

        $config['parseValue'] = static function (array $value) use ($applied, &$appliedToFields, $parseValue): mixed {
            $value = self::transformInput(self::transformInputs($value, $appliedToFields), $applied);

            return $parseValue ? $parseValue($value) : $value;
        };

        return $config;
    }

    /**
     * @param array<string,mixed> $values
     * @param array<string,Applied> $applied
     * @return array<string,mixed>
     */
    public static function transformInputs(array $values, array $applied): array
    {
        foreach (array_intersect_key($applied, $values) as $name => $appliedToValue) {
            $values[$name] = self::transformInput($values[$name], $appliedToValue);
        }

        return $values;
    }

    /**
     * @return Applied
     */
    private static function resolve(mixed $directives, string $location): array
    {
        if (!\is_array($directives)) {
            throw new InvalidArgumentException("The directives used on $location must be an array, got " . get_debug_type($directives));
        }

        $applied = $used = [];

        foreach ($directives as $entry) {
            [$class, $args] = \is_array($entry) ? $entry + [null, []] : [$entry, []];

            if (!\is_array($args) || !(\is_string($class) || \is_object($class)) || !is_a($class, Directive::class, true)) {
                throw new InvalidArgumentException(\sprintf(
                    'The directives used on %s must be classes extending %s, or pairs of class and arguments, got %s',
                    $location,
                    Directive::class,
                    \is_string($class) ? $class : get_debug_type($class),
                ));
            }

            /** @var Directive $directive */
            $directive = \is_string($class) ? app()->make($class) : $class;

            if (!\in_array($location, $directive->locations(), true)) {
                throw new InvalidArgumentException("Directive \"@$directive->name\" may not be used on $location");
            }

            if (isset($used[$directive->name]) && !$directive->isRepeatable) {
                throw new InvalidArgumentException("Directive \"@$directive->name\" is not repeatable, but used multiple times on the same $location");
            }

            $used[$directive->name] = true;
            $applied[] = [$directive, $directive->transformArgs(self::coerceArgs($directive, $args))];
        }

        return $applied;
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private static function coerceArgs(Directive $directive, array $args): array
    {
        // Input objects have the same rules
        $type = new InputObjectType(['name' => $directive->name, 'fields' => $directive->config['args'] ?? []]);
        $result = Value::coerceInputValue($args, $type, null, null, 1);

        if ($result['errors']) {
            $error = $result['errors'][0];

            throw new InvalidArgumentException("Invalid arguments at @$directive->name{$error->printInputPath()}: {$error->getMessage()}");
        }

        return $result['value'];
    }
}
