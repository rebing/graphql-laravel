<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Unit\DirectiveTests;

use Closure;
use GraphQL\Deferred;
use GraphQL\Error\UserError;
use GraphQL\Executor\ExecutionResult;
use GraphQL\Executor\Executor;
use GraphQL\Executor\ReferenceExecutor;
use GraphQL\Language\DirectiveLocation;
use GraphQL\Type\Definition\CustomScalarType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Illuminate\Pagination\LengthAwarePaginator;
use PHPUnit\Framework\Attributes\DataProvider;
use Rebing\GraphQL\Support\Contracts\FieldDirective;
use Rebing\GraphQL\Support\Contracts\OperationDirective;
use Rebing\GraphQL\Support\Directive;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\InputType;
use Rebing\GraphQL\Support\InterfaceType;
use Rebing\GraphQL\Support\Mutation;
use Rebing\GraphQL\Support\OperationParams;
use Rebing\GraphQL\Support\Query;
use Rebing\GraphQL\Support\Type as GraphQLType;
use Rebing\GraphQL\Support\UnionType;

/**
 * How directives behave while operations are executed.
 */
class DirectiveExecutionTest extends DirectiveTestCase
{
    /**
     * @param array<string,mixed> $expected
     * @param array<string,mixed>|null $variables
     */
    #[DataProvider('dataForOperations')]
    public function testOperations(string $query, array $expected, ?array $variables = null): void
    {
        self::assertSame(['data' => $expected], GraphQL::query($query, $variables));
    }

    /**
     * @return array<string,array{0:string,1:array<string,mixed>,2?:array<string,mixed>}>
     */
    public static function dataForOperations(): array
    {
        return [
            'FIELD: works with any kind of resolver, but not privacy' => [
                '{ name @suffix item { plain @suffix method @suffix deferred @suffix private @suffix __typename @suffix } }',
                ['name' => 'name!', 'item' => ['plain' => 'plain!', 'method' => 'method!', 'deferred' => 'deferred!', 'private' => null, '__typename' => 'Item!']],
            ],
            'arguments of directives can be variables' => ['query ($v: String) { name @suffix(text: $v) }', ['name' => 'namev'], ['v' => 'v']],
            'several directives pass the value from left to right' => ['{ name @repeatable(text: "1") @suffix(text: "2") @repeatable(text: "3") }', ['name' => 'name123']],
            'a directive not calling $next skips the resolver and the directives on its left' => ['{ name @suffix @replace(by: "x") @repeatable }', ['name' => 'x+']],
            'aliases are separate fields' => ['{ a: name @suffix b: name }', ['a' => 'name!', 'b' => 'name']],
            'a field selected several times gets the directives of any selection' => ['{ name name @suffix name }', ['name' => 'name!']],
            'the same directive on several selections of a field applies once' => ['{ name @suffix name @suffix }', ['name' => 'name!']],
            'built-in @skip and @include still work' => ['{ name @suffix a: name @skip(if: true) ... @include(if: false) @suffix { b: name } }', ['name' => 'name!']],
            'directives not extending Support\\Directive are ignored' => ['query @exampleDirective { name }', ['name' => 'name']],
            'QUERY: several directives' => ['query @suffix(text: "1") @repeatable(text: "2") { name }', ['name' => 'name12']],
            'QUERY: arguments can be variables' => ['query ($v: String) @suffix(text: $v) { name }', ['name' => 'namev'], ['v' => 'v']],
            'MUTATION' => ['mutation @suffix { name }', ['name' => 'name!']],
            'MUTATION: several directives and variables' => ['mutation ($v: String) @suffix(text: $v) @repeatable(text: "2") { name }', ['name' => 'namev2'], ['v' => 'v']],
            'SUBSCRIPTION' => ['subscription @suffix { name }', ['name' => 'name!']],
            'SUBSCRIPTION: several directives and variables' => ['subscription ($v: String) @suffix(text: $v) @repeatable(text: "2") { name }', ['name' => 'namev2'], ['v' => 'v']],
            'VARIABLE_DEFINITION: only variables with a value are transformed' => ['query ($v: String @suffix, $w: String @suffix) { name(name: $v) a: name(name: $w) }', ['name' => 'v!', 'a' => 'name'], ['v' => 'v']],
            'INLINE_FRAGMENT: not applied to nested fields' => ['{ ... @suffix { name item { plain } } }', ['name' => 'name!', 'item' => ['plain' => 'plain']]],
            'FRAGMENT_SPREAD: only applied to the fields of the fragment' => ['{ item { ...F @suffix method } } fragment F on Item { plain }', ['item' => ['plain' => 'plain!', 'method' => 'method']]],
            'FRAGMENT_DEFINITION' => ['{ item { ...F } } fragment F on Item @suffix { plain }', ['item' => ['plain' => 'plain!']]],
            'nested fragments apply from the innermost to the outermost' => [
                '{ item { ... @repeatable(text: "5") { ...F @repeatable(text: "4") } } } fragment F on Item @repeatable(text: "3") { ... @repeatable(text: "2") { plain @repeatable(text: "1") } }',
                ['item' => ['plain' => 'plain12345']],
            ],
            '__typename does not get the directives of fragments' => ['{ item { ... @suffix { plain __typename } } }', ['item' => ['plain' => 'plain!', '__typename' => 'Item']]],
            'QUERY: gets variables after the directives of their definitions' => ['query ($v: String @suffix) @suffix(text: $v) { name }', ['name' => 'namev!'], ['v' => 'v']],
            'a fragment spread twice with the same directives applies them once' => ['{ item { ...F @suffix ...F @suffix } } fragment F on Item { plain }', ['item' => ['plain' => 'plain!']]],
            'a fragment spread twice gets the directives of both spreads' => ['{ item { ...F ...F @suffix } } fragment F on Item { plain }', ['item' => ['plain' => 'plain!']]],
            'a fragment spread at different levels only gets the directives of its level' => [
                '{ item { ...F @suffix self { ...F } } } fragment F on Item { plain }',
                ['item' => ['plain' => 'plain!', 'self' => ['plain' => 'plain']]],
            ],
        ];
    }

    #[DataProvider('dataForInvalidOperations')]
    public function testInvalidOperations(string $query, string $expected): void
    {
        self::assertSame($expected, GraphQL::query($query)['errors'][0]['message'] ?? null);
    }

    /**
     * @return array<string,array{string,string}>
     */
    public static function dataForInvalidOperations(): array
    {
        return [
            'a field selected several times with different arguments for a directive' => ['{ name @suffix(text: "a") name @suffix(text: "b") }', 'Directive "@suffix" is used with different arguments for the same field.'],
            'the same, through fragments' => ['{ item { ...F @suffix(text: "a") ...F @suffix(text: "b") } } fragment F on Item { plain }', 'Directive "@suffix" is used with different arguments for the same field.'],
            'a fragment spread with more than 10 different combinations of directives' => [
                '{ item { ' . implode(' ', array_map(static fn (int $i): string => "...F @suffix(text: \"$i\")", range(1, 11))) . ' } } fragment F on Item { plain }',
                'Fragment "F" is used with too many different directives.',
            ],
            'a location the directive does not support' => ['{ ... @replace(by: "x") { name } }', 'Directive "replace" may not be used on "INLINE_FRAGMENT".'],
            'variables are validated after being transformed' => ['query ($v: String = "12345" @suffix) { name(name: $v) }', 'validation'],
            'an exception thrown by an operation directive' => ['query @replace(by: "x") { name }', 'Internal server error'],
            'the same, for a mutation' => ['mutation @replace(by: "x") { name }', 'Internal server error'],
            'the same, for a subscription' => ['subscription @replace(by: "x") { name }', 'Internal server error'],
            'errors of a mutation are kept by its directives' => ['mutation @suffix { name(name: "123456") }', 'validation'],
            'errors of a subscription are kept by its directives' => ['subscription @suffix { name(name: "123456") }', 'validation'],
        ];
    }

    public function testExecutorIsOnlyReplacedWhenNeeded(): void
    {
        $original = Executor::getImplementationFactory();
        $used = [];
        $custom = static function (mixed ...$args) use (&$used) {
            $used[] = true;

            return ReferenceExecutor::create(...$args);
        };

        try {
            GraphQL::query('{ name @suffix }');
            self::assertSame($original, Executor::getImplementationFactory());

            Executor::setImplementationFactory($custom);
            self::assertSame(['data' => ['name' => 'name']], GraphQL::query('{ name }'));
            self::assertCount(1, $used);

            // Never silently ignored
            self::assertArrayHasKey('errors', GraphQL::query('{ name @suffix }'));
            self::assertSame($custom, Executor::getImplementationFactory());
        } finally {
            Executor::setImplementationFactory($original);
        }
    }

    public function testDefaultFieldResolver(): void
    {
        config(['graphql.defaultFieldResolver' => static fn (): string => 'custom']);

        self::assertSame('custom!', GraphQL::query('{ item { plain @suffix } }')['data']['item']['plain']);
    }

    public function testNestedFragmentsStayBounded(): void
    {
        $query = '{ item { ...F0 } } fragment F15 on Item { plain }';

        for ($i = 0; $i < 15; $i++) {
            $query .= \sprintf(' fragment F%d on Item { ...F%2$d @repeatable(text: "a") ...F%2$d @repeatable(text: "b") }', $i, $i + 1);
        }

        $start = microtime(true);
        $message = GraphQL::query($query)['errors'][0]['message'];

        self::assertStringContainsString('is used with too many different directives', $message);
        // Without the limits, the time would double with each level of fragments
        self::assertLessThan(2, microtime(true) - $start);
    }

    public function testLongChainsOfFragmentsAreRejected(): void
    {
        $spreads = implode(' ', array_map(static fn (int $i): string => "a$i: self { ...F0 }", range(1, 100)));
        // Longer than allowed, but short enough for the recursion limit of newer webonyx/graphql-php parsers
        $query = "{ item { $spreads } } fragment F200 on Item { plain }";

        for ($i = 0; $i < 200; $i++) {
            $query .= \sprintf(' fragment F%d on Item { ...F%d @suffix }', $i, $i + 1);
        }

        $start = microtime(true);
        $result = GraphQL::query($query);

        self::assertSame('Too many directives are used by nested fragments.', $result['errors'][0]['message']);
        // Without the limits, each fragment would collect the fields of the whole chain again
        self::assertLessThan(5, microtime(true) - $start);
    }

    public function testSharedFieldIsOnlyTransformedOnce(): void
    {
        GraphQL::addType(new class extends InterfaceType {
            protected $attributes = ['name' => 'Shared', 'directives' => [[SuffixDirective::class, ['text' => 'never']]]];

            public function fields(): array
            {
                return ['field' => [
                    'type' => Type::string(),
                    'args' => ['arg' => ['type' => Type::string(), 'directives' => [[SuffixDirective::class, ['text' => '1']]]]],
                    'directives' => [[SuffixDirective::class, ['text' => '2']]],
                    'resolve' => static fn (mixed $root, array $args): string => $args['arg'],
                ]];
            }
        }, 'Shared');
        GraphQL::addType(new class extends GraphQLType {
            protected $attributes = ['name' => 'Sharing', 'directives' => [[SuffixDirective::class, ['text' => '3']]]];

            public function fields(): array
            {
                /** @var \GraphQL\Type\Definition\InterfaceType $interface */
                $interface = GraphQL::type('Shared');

                return $interface->getFields();
            }
        }, 'Sharing');
        GraphQL::addSchema('shared', GraphQL::buildSchemaFromConfig(['query' => [
            'sharing' => ['type' => GraphQL::type('Sharing'), 'resolve' => static fn (): array => []],
        ]]));

        self::assertSame('a123', GraphQL::query('{ sharing { field(arg: "a") } }', null, ['schema' => 'shared'])['data']['sharing']['field']);
    }

    public function testNestedArgumentsAreValidatedAfterTransformation(): void
    {
        $fields = ['field' => [
            'type' => Type::string(),
            'args' => ['arg' => ['type' => Type::string(), 'rules' => ['max:5'], 'directives' => [SuffixDirective::class]]],
            'resolve' => static fn (mixed $root, array $args): string => $args['arg'],
        ]];

        self::assertSame(['data' => ['object' => ['field' => '1234!']]], $this->queryObject('{ object { field(arg: "1234") } }', $fields));
        self::assertSame('validation', $this->queryObject('{ object { field(arg: "12345") } }', $fields)['errors'][0]['message']);
    }

    public function testOwnKeysOfFieldsAreKept(): void
    {
        $fields = ['field' => [
            'type' => Type::string(),
            'args' => ['arg' => ['type' => Type::string()]],
            'resolve' => static fn (mixed $root, array $args): string => $args['arg'],
            // Not used by the package, also for its internal keys
            'transformArgs' => 'own value',
        ]];

        self::assertSame(['data' => ['object' => ['field' => 'a']]], $this->queryObject('{ object { field(arg: "a") } }', $fields));
    }

    public function testDefaultResolverIsTheSameWithDirectives(): void
    {
        $fields = ['plain' => ['type' => Type::string()], 'field' => ['type' => Type::string(), 'directives' => [SuffixDirective::class]]];
        $custom = static fn (): string => 'custom';

        self::assertSame(
            ['plain' => 'custom', 'field' => 'custom!'],
            $this->queryObject('{ object { plain field } }', $fields, ['resolveField' => $custom])['data']['object'],
        );

        $original = Executor::getDefaultFieldResolver();
        Executor::setDefaultFieldResolver($custom);

        try {
            self::assertSame(['plain' => 'custom', 'field' => 'custom!'], $this->queryObject('{ object { plain field } }', $fields)['data']['object']);
        } finally {
            Executor::setDefaultFieldResolver($original);
        }
    }

    public function testReturnedErrorIsNotTransformed(): void
    {
        $directive = new class extends SuffixDirective {
            public function transform(mixed $value, array $directiveArgs): string
            {
                return strtoupper($value);
            }
        };
        $result = $this->queryObject('{ object { field } }', ['field' => [
            'type' => Type::string(),
            'directives' => [$directive],
            'resolve' => static fn (): UserError => new UserError('boom'),
        ]]);

        self::assertSame('boom', $result['errors'][0]['message']);
    }

    /**
     * The variables of operations using directives must not be parsed more often
     * than with built-in directives, as parsing may have side effects.
     */
    public function testVariablesAreNotParsedAgain(): void
    {
        $calls = [];
        $scalar = new CustomScalarType([
            'name' => 'Counted',
            'serialize' => static fn (mixed $value): mixed => $value,
            'parseValue' => static function (mixed $value) use (&$calls): mixed {
                $calls[] = $value;

                return $value;
            },
            'parseLiteral' => static fn (): string => '',
        ]);
        GraphQL::addSchema('counted', GraphQL::buildSchemaFromConfig([
            'query' => ['field' => ['type' => Type::string(), 'args' => ['arg' => ['type' => $scalar]], 'resolve' => static fn (mixed $root, array $args): string => $args['arg']]],
            'types' => [],
            'directives' => [SuffixDirective::class],
        ]));
        $this->register($scalar);

        self::assertSame(['data' => ['field' => 'a']], GraphQL::query('query ($v: Counted) { field(arg: $v) @include(if: true) }', ['v' => 'a'], ['schema' => 'counted']));
        $maxCalls = \count($calls); // Depending on the version, webonyx/graphql-php parses them again because of the directive
        $calls = [];
        self::assertSame(['data' => ['field' => 'a!']], GraphQL::query('query ($v: Counted) { field(arg: $v) @suffix }', ['v' => 'a'], ['schema' => 'counted']));
        self::assertLessThanOrEqual($maxCalls, \count($calls)); // @phpstan-ignore staticMethod.alreadyNarrowedType (changed by reference)
    }

    private function wrapDirective(): Directive
    {
        return new class extends SuffixDirective implements FieldDirective {
            protected $attributes = ['name' => 'wrap'];

            public function handle(array $directiveArgs, mixed $root, array $args, mixed $context, ResolveInfo $info, Closure $next): mixed
            {
                try {
                    return $info->fieldName . '<' . $next($root, $args, $context, $info) . '>';
                } catch (UserError $error) {
                    return 'caught ' . $error->getMessage();
                }
            }
        };
    }

    private function reverseDirective(): Directive
    {
        return new class extends SuffixDirective {
            protected $attributes = ['name' => 'reverse'];

            public function transform(mixed $value, array $directiveArgs): mixed
            {
                return array_reverse($value);
            }
        };
    }

    /**
     * @param array<string,mixed> $expected
     */
    #[DataProvider('dataForRootFieldDefinitions')]
    public function testRootFieldDefinitions(string $query, array $expected): void
    {
        $field = new class extends Mutation {
            protected $attributes = [
                'name' => 'field',
                'directives' => [[SuffixDirective::class, ['text' => '2']]],
            ];

            public function type(): Type
            {
                return Type::string();
            }

            public function args(): array
            {
                return ['arg' => [
                    'type' => Type::string(),
                    'alias' => 'aliased',
                    'rules' => ['max:3'],
                    'directives' => [[SuffixDirective::class, ['text' => '1']]],
                ]];
            }

            public function authorize($root, array $args, $ctx, ?ResolveInfo $resolveInfo = null): bool
            {
                return 'no1' !== $args['arg'];
            }

            /**
             * @param array<string,string> $args
             */
            public function resolve(mixed $root, array $args): string
            {
                return $args['aliased'];
            }
        };
        // `Query` and `Mutation` only differ by name
        GraphQL::addSchema('root', GraphQL::buildSchemaFromConfig(['query' => ['field' => $field], 'mutation' => ['field' => $field], 'directives' => [SuffixDirective::class]]));

        foreach (['query', 'mutation'] as $operation) {
            $result = GraphQL::query("$operation $query", ['v' => 'a'], ['schema' => 'root']);

            self::assertSame($expected, isset($result['errors']) ? array_column($result['errors'], 'message') : $result['data'], $operation);
        }
    }

    /**
     * @return array<string,array{string,array<mixed>}>
     */
    public static function dataForRootFieldDefinitions(): array
    {
        return [
            'literal' => ['{ field(arg: "a") }', ['field' => 'a12']],
            'variable' => ['($v: String) { field(arg: $v) }', ['field' => 'a12']],
            'before FIELD' => ['{ field(arg: "a") @suffix(text: "3") }', ['field' => 'a123']],
            'rules get the transformed argument' => ['{ field(arg: "123") }', ['validation']],
            'authorize gets the transformed argument' => ['{ field(arg: "no") }', ['Unauthorized']],
        ];
    }

    /**
     * @param array<string,mixed> $expected
     * @param array<string,mixed> $variables
     */
    #[DataProvider('dataForTypes')]
    public function testTypes(string $query, array $expected, array $variables = []): void
    {
        GraphQL::addType(new class extends InterfaceType {
            protected $attributes = ['name' => 'Named', 'directives' => [SuffixDirective::class]];

            public function fields(): array
            {
                return ['label' => ['type' => Type::string(), 'directives' => [SuffixDirective::class]]];
            }

            /**
             * @param array<string,string> $root
             */
            public function resolveType(array $root): Type
            {
                return GraphQL::type($root['type']);
            }
        }, 'Named');
        GraphQL::addType(new class extends UnionType {
            protected $attributes = ['name' => 'Pet'];

            public function types(): array
            {
                return [GraphQL::type('Cat'), GraphQL::type('Dog')];
            }

            /**
             * @param array<string,string> $root
             */
            public function resolveType(array $root): Type
            {
                return GraphQL::type($root['type']);
            }
        }, 'Pet');

        foreach (['Cat' => [], 'Dog' => [], 'Paged' => [[SuffixDirective::class, ['text' => '2']]]] as $name => $directives) {
            GraphQL::addType(new class(['name' => $name, 'directives' => $directives]) extends GraphQLType {
                /**
                 * @param array<string,mixed> $attributes
                 */
                public function __construct(protected $attributes)
                {
                }

                public function fields(): array
                {
                    return ['label' => ['type' => Type::string()]];
                }

                public function interfaces(): array
                {
                    return [GraphQL::type('Named')];
                }
            }, $name);
        }
        GraphQL::addType(new class extends InputType {
            protected $attributes = ['name' => 'Inner', 'directives' => [[SuffixDirective::class, ['text' => '2']]]];

            public function fields(): array
            {
                return ['field' => ['type' => Type::string(), 'directives' => [[SuffixDirective::class, ['text' => '1']]]]];
            }
        }, 'Inner');
        GraphQL::addType(new class extends InputType {
            protected $attributes = ['name' => 'Outer'];

            public function fields(): array
            {
                return [
                    'inner' => ['type' => GraphQL::type('Inner')],
                    'list' => ['type' => GraphQL::type('[Inner!]')],
                ];
            }
        }, 'Outer');
        $this->register(new CustomScalarType(['name' => 'Scalar', 'directives' => [SuffixDirective::class]])); // @phpstan-ignore argument.type

        $cat = ['type' => 'Cat', 'label' => 'cat'];
        $dog = ['type' => 'Dog', 'label' => 'dog'];
        $json = static fn (mixed $root, array $args): string => \Safe\json_encode($args);
        GraphQL::addSchema('types', GraphQL::buildSchemaFromConfig([
            'query' => [
                'named' => ['type' => GraphQL::type('Named'), 'resolve' => static fn (): array => $cat],
                'pets' => ['type' => GraphQL::type('[Pet]'), 'resolve' => static fn (): array => [$cat, $dog]],
                'tags' => ['type' => GraphQL::type('[String]'), 'resolve' => static fn (): array => ['a', 'b']],
                'paged' => ['type' => GraphQL::paginate('Paged'), 'resolve' => static fn (): LengthAwarePaginator => new LengthAwarePaginator([['label' => 'a']], 1, 10)],
                'echo' => ['type' => Type::string(), 'resolve' => $json, 'args' => [
                    'list' => ['type' => GraphQL::type('[String]')],
                    'transformed' => ['type' => GraphQL::type('[String]'), 'directives' => [SuffixDirective::class]],
                    'inner' => ['type' => GraphQL::type('Inner')],
                    'outer' => ['type' => GraphQL::type('Outer')],
                    'scalar' => ['type' => GraphQL::type('Scalar')],
                    'scalars' => ['type' => GraphQL::type('[Scalar]')],
                ]],
            ],
            'directives' => [SuffixDirective::class, $this->reverseDirective()::class],
        ]));

        self::assertSame(['data' => $expected], GraphQL::query($query, $variables, ['schema' => 'types']));
    }

    /**
     * @return array<string,array{0:string,1:array<string,mixed>,2?:array<string,mixed>}>
     */
    public static function dataForTypes(): array
    {
        $outer = ['inner' => ['field' => 'a'], 'list' => [['field' => 'b'], ['field' => 'c']]];
        $transformedOuter = '{"outer":{"inner":{"field":"a12"},"list":[{"field":"b12"},{"field":"c12"}]}}';

        return [
            'INTERFACE, not executed for its types' => ['{ named { label } }', ['named' => ['label' => 'cat']]],
            'FRAGMENT_SPREAD, interface' => ['{ named { ...N @suffix } } fragment N on Named { label }', ['named' => ['label' => 'cat!']]],
            'INLINE_FRAGMENT, only the matching type' => [
                '{ named { ... on Cat @suffix(text: "1") { label } ... on Dog @suffix(text: "2") { label } } }',
                ['named' => ['label' => 'cat1']],
            ],
            'fragments, union' => [
                '{ pets { ... on Cat @suffix(text: "1") { label } ...D @suffix(text: "2") } } fragment D on Dog { label }',
                ['pets' => [['label' => 'cat1'], ['label' => 'dog2']]],
            ],
            'INLINE_FRAGMENT, interface within a union' => ['{ pets { ... on Named @suffix { label } } }', ['pets' => [['label' => 'cat!'], ['label' => 'dog!']]]],
            'FIELD, list of scalars' => ['{ tags @reverse }', ['tags' => ['b', 'a']]],
            'FIELD, list of objects' => ['{ pets @reverse { ... on Named { label @suffix } } }', ['pets' => [['label' => 'dog!'], ['label' => 'cat!']]]],
            'OBJECT, paginated' => ['{ paged { data { label } total } }', ['paged' => ['data' => [['label' => 'a2']], 'total' => 1]]],
            'VARIABLE_DEFINITION, list' => ['query ($v: [String] @suffix) { echo(list: $v) }', ['echo' => '{"list":["a!","b!"]}'], ['v' => ['a', 'b']]],
            'VARIABLE_DEFINITION, input object' => ['query ($v: Inner @suffix(text: "3")) { echo(inner: $v) }', ['echo' => '{"inner":{"field":"a123"}}'], ['v' => ['field' => 'a']]],
            'ARGUMENT_DEFINITION, list' => ['{ echo(transformed: ["a", "b"]) }', ['echo' => '{"transformed":["a!","b!"]}']],
            'INPUT_OBJECT, nested variable' => ['query ($v: Outer) { echo(outer: $v) }', ['echo' => $transformedOuter], ['v' => $outer]],
            'INPUT_OBJECT, nested literal' => ['{ echo(outer: {inner: {field: "a"}, list: [{field: "b"}, {field: "c"}]}) }', ['echo' => $transformedOuter]],
            'SCALAR, variable' => ['query ($v: Scalar) { echo(scalar: $v) }', ['echo' => '{"scalar":"a!"}'], ['v' => 'a']],
            'SCALAR, variable used along with directives' => [
                'query ($v: Scalar @suffix(text: "2")) { echo(scalar: $v) @include(if: true) @suffix(text: "3") }',
                ['echo' => '{"scalar":"a!2"}3'],
                ['v' => 'a'],
            ],
            'SCALAR, list' => ['query ($v: [Scalar], $w: Scalar) { echo(scalars: $v) a: echo(scalars: [$w, "c"]) }', ['echo' => '{"scalars":["a!"]}', 'a' => '{"scalars":["b!","c!"]}'], ['v' => ['a'], 'w' => 'b']],
        ];
    }

    /**
     * @param array<string,mixed> $expected
     */
    #[DataProvider('dataForHandle')]
    public function testHandle(string $query, array $expected): void
    {
        $directive = $this->wrapDirective();
        GraphQL::addType(new class($directive) extends GraphQLType {
            protected $attributes = ['name' => 'Wrapped'];

            public function __construct(Directive $directive)
            {
                $this->attributes['directives'] = [$directive];
            }

            public function fields(): array
            {
                return ['a' => ['type' => Type::string()]];
            }
        }, 'Wrapped');
        GraphQL::addSchema('handle', GraphQL::buildSchemaFromConfig([
            'query' => [
                'plain' => ['type' => Type::string(), 'resolve' => static fn (): string => 'x'],
                'defined' => ['type' => Type::string(), 'directives' => [$directive], 'resolve' => static fn (): string => 'x'],
                'object' => ['type' => GraphQL::type('Wrapped'), 'resolve' => static fn (): array => ['a' => 'x']],
                'failing' => ['type' => Type::string(), 'resolve' => static fn (): string => throw new UserError('boom')],
                'deferred' => ['type' => Type::string(), 'resolve' => static fn (): Deferred => new Deferred(static fn (): string => throw new UserError('later'))],
            ],
            'directives' => [$directive::class, SuffixDirective::class],
        ]));

        $result = GraphQL::query($query, null, ['schema' => 'handle']);
        $errors = array_map(static fn (array $error): array => [$error['message'], $error['path']], $result['errors'] ?? []);

        self::assertSame($expected, $result['data'] + ($errors ? ['errors' => $errors] : []));
    }

    /**
     * @return array<string,array{string,array<string,mixed>}>
     */
    public static function dataForHandle(): array
    {
        return [
            'FIELD_DEFINITION' => ['{ defined }', ['defined' => 'defined<x>']],
            'OBJECT' => ['{ object { a } }', ['object' => ['a' => 'a<x>']]],
            'INLINE_FRAGMENT' => ['{ ... @wrap { plain } }', ['plain' => 'plain<x>']],
            'FRAGMENT_SPREAD' => ['{ ...F @wrap } fragment F on Query { plain }', ['plain' => 'plain<x>']],
            'FRAGMENT_DEFINITION' => ['{ ...F } fragment F on Query @wrap { plain }', ['plain' => 'plain<x>']],
            'exception caught by the directive' => ['{ failing @wrap }', ['failing' => 'caught boom']],
            'exceptions only affect their own field' => [
                '{ failing @suffix deferred @suffix plain @suffix }',
                ['failing' => null, 'deferred' => null, 'plain' => 'x!', 'errors' => [['boom', ['failing']], ['later', ['deferred']]]],
            ],
        ];
    }

    public function testSchemasHaveTheirOwnDirectives(): void
    {
        $other = new class extends SuffixDirective {
            public function transform(mixed $value, array $directiveArgs): string
            {
                return 'other';
            }
        };
        $query = ['name' => ['type' => Type::string(), 'resolve' => static fn (): string => 'name']];
        GraphQL::addSchema('other', GraphQL::buildSchemaFromConfig(['query' => $query, 'directives' => [$other::class]]));
        GraphQL::addSchema('without', GraphQL::buildSchemaFromConfig(['query' => $query]));

        foreach ([1, 2] as $_) {
            self::assertSame('name!', GraphQL::query('{ name @suffix }')['data']['name']);
            self::assertSame('other', GraphQL::query('{ name @suffix }', null, ['schema' => 'other'])['data']['name']);
            self::assertSame('Unknown directive "@suffix".', GraphQL::query('{ name @suffix }', null, ['schema' => 'without'])['errors'][0]['message']);
        }
    }

    public function testNestedQueries(): void
    {
        $nested = static fn (string $query): array => [
            'type' => Type::string(),
            'resolve' => static fn (): string => GraphQL::query($query)['data']['name'],
        ];
        GraphQL::addSchema('nested', GraphQL::buildSchemaFromConfig([
            'query' => ['with' => $nested('query @suffix(text: "1") { name @suffix(text: "0") }'), 'without' => $nested('{ name }')],
            'directives' => [SuffixDirective::class],
        ]));

        self::assertSame(
            ['data' => ['with' => 'name012', 'without' => 'name2', 'a' => 'name01', 'b' => 'name']],
            GraphQL::query('{ with @suffix(text: "2") without @suffix(text: "2") a: with b: without }', null, ['schema' => 'nested']),
        );
        self::assertSame(['data' => ['with' => 'name01', 'without' => 'name']], GraphQL::query('{ with without }', null, ['schema' => 'nested']));
        self::assertSame([ReferenceExecutor::class, 'create'], Executor::getImplementationFactory());
    }

    public function testOperationDirectivesGetTheSchemaName(): void
    {
        $directive = new class extends Directive implements OperationDirective {
            /** @var list<string> */
            public static array $schemaNames = [];

            protected $attributes = ['name' => 'schemaName'];

            public function locations(): array
            {
                return [DirectiveLocation::QUERY];
            }

            public function handleOperation(array $directiveArgs, string $schemaName, OperationParams $params, mixed $context, Closure $next): ExecutionResult
            {
                self::$schemaNames[] = $schemaName;

                return $next();
            }
        };
        $query = ['name' => ['type' => Type::string(), 'resolve' => static fn (): string => 'name']];

        foreach (['first', 'second'] as $schemaName) {
            GraphQL::addSchema($schemaName, GraphQL::buildSchemaFromConfig(['query' => $query, 'directives' => [$directive::class]]));
            GraphQL::query('query @schemaName { name }', null, ['schema' => $schemaName]);
        }

        self::assertSame(['first', 'second'], $directive::$schemaNames);
    }
}
