<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Unit\DirectiveTests;

use GraphQL\Deferred;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ScalarType;
use GraphQL\Type\Definition\Type;
use Rebing\GraphQL\Support\AppliedDirectives;
use Rebing\GraphQL\Support\Contracts\TypeConvertible;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\Query;
use Rebing\GraphQL\Support\Type as GraphQLType;
use Rebing\GraphQL\Tests\Support\Directives\ExampleDirective;
use Rebing\GraphQL\Tests\TestCase;

/**
 * The fixtures of `SuffixDirective`, which most tests rely on, make every step visible:
 * - `transform()` and `transformInput()` append the argument `text`, by default `!`
 * - `extend()` appends the location and `text` to the description, e.g. `OBJECT!`
 * - `handleOperation()` appends `text` to the field `name` of the result
 */
abstract class DirectiveTestCase extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $name = new class extends Query {
            protected $attributes = ['name' => 'name'];

            public function type(): Type
            {
                return Type::string();
            }

            public function args(): array
            {
                return ['name' => ['type' => Type::string(), 'rules' => ['max:5']]];
            }

            /**
             * @param array<string,string> $args
             */
            public function resolve(mixed $root, array $args): string
            {
                return $args['name'] ?? 'name';
            }
        };
        $item = new class extends GraphQLType {
            protected $attributes = ['name' => 'Item'];

            public function fields(): array
            {
                return [
                    'plain' => ['type' => Type::string()],
                    'method' => ['type' => Type::string()],
                    'deferred' => ['type' => Type::string(), 'resolve' => static fn (): Deferred => new Deferred(static fn (): string => 'deferred')],
                    'private' => ['type' => Type::string(), 'privacy' => static fn (): bool => false],
                    'self' => ['type' => GraphQL::type('Item'), 'resolve' => static fn (array $root): array => $root],
                ];
            }

            protected function resolveMethodField(): string
            {
                return 'method';
            }
        };

        $app['config']->set('graphql.schemas.default', [
            'mutation' => ['name' => $name],
            'subscription' => ['name' => $name],
            'directives' => [SuffixDirective::class, RepeatableDirective::class, ReplaceDirective::class, ExampleDirective::class],
        ]);
        $app['config']->set('graphql.types', ['Item' => $item]);
        // The rules are static, thus `null` wouldn't reset them
        $app['config']->set('graphql.security', ['query_max_complexity' => 100000, 'query_max_depth' => 100, 'disable_introspection' => false]);
        $app['config']->set('graphql.schemas.default.query', [
            'name' => $name,
            'item' => new class extends Query {
                protected $attributes = ['name' => 'item'];

                public function type(): Type
                {
                    return GraphQL::type('Item');
                }

                /**
                 * @return array<string,string>
                 */
                public function resolve(): array
                {
                    return ['plain' => 'plain', 'private' => 'secret'];
                }
            },
        ]);
    }

    protected function register(ObjectType|ScalarType $type): void
    {
        GraphQL::addType(new class($type) implements TypeConvertible {
            public function __construct(private Type $type)
            {
            }

            public function toType(): Type
            {
                return $this->type;
            }
        }, $type->name);
    }

    /**
     * @param array<string,mixed> $fields
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    protected function queryObject(string $query, array $fields, array $config = []): array
    {
        $object = new ObjectType(['name' => 'Object', 'fields' => AppliedDirectives::fields($fields)] + $config);
        $this->register($object);
        GraphQL::type('Object', true);
        $root = new class($object) extends Query {
            protected $attributes = ['name' => 'object'];

            public function __construct(private ObjectType $object)
            {
            }

            public function type(): Type
            {
                return $this->object;
            }

            /**
             * @return array<string,string>
             */
            public function resolve(): array
            {
                return ['field' => 'field', 'plain' => 'plain'];
            }
        };
        GraphQL::addSchema('object', GraphQL::buildSchemaFromConfig(['query' => [$root], 'directives' => [SuffixDirective::class]]));

        return GraphQL::query($query, null, ['schema' => 'object']);
    }
}
