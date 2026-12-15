<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Unit\DirectiveTests;

use Closure;
use GraphQL\Type\Definition\CustomScalarType;
use GraphQL\Type\Definition\EnumType as GraphqlEnumType;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Rebing\GraphQL\Support\Contracts\TypeConvertible;
use Rebing\GraphQL\Support\EnumType;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\InputType;
use Rebing\GraphQL\Support\InterfaceType;
use Rebing\GraphQL\Support\Mutation;
use Rebing\GraphQL\Support\Query;
use Rebing\GraphQL\Support\Type as GraphQLType;
use Rebing\GraphQL\Support\UnionType;
use Rebing\GraphQL\Tests\TestCase;

/**
 * Shows how to use directives, with one example per interface at all of its locations:
 *
 * - `UpperDirective`: a `ValueDirective`, changing resolved values
 * - `CanDirective`: a `FieldDirective`, wrapping the resolver of a field
 * - `TrimDirective`: an `InputDirective`, changing input values before they are validated
 * - `TimingDirective`: an `OperationDirective`, wrapping the execution of an operation
 * - `SinceDirective`: a `SchemaDirective`, changing definitions while the schema is built
 */
class DirectiveUsageTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('graphql.types', [
            'Node' => new class extends InterfaceType {
                protected $attributes = [
                    'name' => 'Node',
                    'directives' => [[SinceDirective::class, ['version' => '1.0']]],
                ];

                public function fields(): array
                {
                    return ['id' => ['type' => Type::string()]];
                }
            },
            'Person' => new class extends GraphQLType {
                protected $attributes = [
                    'name' => 'Person',
                    'directives' => [[SinceDirective::class, ['version' => '1.0']]],
                ];

                public function interfaces(): array
                {
                    return [GraphQL::type('Node')];
                }

                public function fields(): array
                {
                    return [
                        'id' => ['type' => Type::string()],
                        'name' => ['type' => Type::string()],
                        'nickname' => [
                            'type' => Type::string(),
                            'directives' => [UpperDirective::class, [SinceDirective::class, ['version' => '1.1']]],
                        ],
                        'email' => [
                            'type' => Type::string(),
                            'directives' => [[CanDirective::class, ['ability' => 'view-email']]],
                        ],
                        'role' => ['type' => GraphQL::type('Role')],
                    ];
                }
            },
            'Secret' => new class extends GraphQLType {
                protected $attributes = [
                    'name' => 'Secret',
                    'directives' => [[CanDirective::class, ['ability' => 'view-secrets']]],
                ];

                public function fields(): array
                {
                    return ['code' => ['type' => Type::string()]];
                }
            },
            'Tag' => new class extends GraphQLType {
                protected $attributes = [
                    'name' => 'Tag',
                    'directives' => [UpperDirective::class],
                ];

                public function fields(): array
                {
                    return [
                        'name' => ['type' => Type::string()],
                        'slug' => ['type' => Type::string()],
                    ];
                }
            },
            'SearchResult' => new class extends UnionType {
                protected $attributes = [
                    'name' => 'SearchResult',
                    'directives' => [[SinceDirective::class, ['version' => '1.3']]],
                ];

                public function types(): array
                {
                    return [GraphQL::type('Person'), GraphQL::type('Tag')];
                }
            },
            'Role' => new class extends EnumType {
                protected $attributes = [
                    'name' => 'Role',
                    'directives' => [[SinceDirective::class, ['version' => '1.0']]],
                    'values' => [
                        'USER' => 'user',
                        'ADMIN' => ['value' => 'admin', 'directives' => [[SinceDirective::class, ['version' => '1.4']]]],
                    ],
                ];
            },
            'PersonInput' => new class extends InputType {
                protected $attributes = [
                    'name' => 'PersonInput',
                    'directives' => [TrimDirective::class, [SinceDirective::class, ['version' => '1.0']]],
                ];

                public function fields(): array
                {
                    return [
                        'name' => ['type' => Type::string()],
                        'email' => ['type' => Type::string()],
                    ];
                }
            },
            'SearchInput' => new class extends InputType {
                protected $attributes = ['name' => 'SearchInput'];

                public function fields(): array
                {
                    return [
                        'text' => ['type' => Type::string(), 'directives' => [TrimDirective::class, [SinceDirective::class, ['version' => '1.3']]]],
                        'raw' => ['type' => Type::string()],
                    ];
                }
            },
            // Scalars get their directives by the config
            'Code' => new class extends CustomScalarType implements TypeConvertible {
                public function __construct()
                {
                    parent::__construct([ // @phpstan-ignore argument.type
                        'name' => 'Code',
                        'directives' => [TrimDirective::class, UpperDirective::class, [SinceDirective::class, ['version' => '1.0']]],
                    ]);
                }

                public function toType(): Type
                {
                    return $this;
                }
            },
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Gate::define('view-email', static fn (?object $user, array $person): bool => $person['public']);
        Gate::define('view-secrets', static fn (?object $user): bool => false);

        $json = static fn (mixed $root, array $args): string => \Safe\json_encode($args);
        $person = static fn (string $name, bool $public = true): array => ['id' => $name, 'name' => $name, 'nickname' => $name, 'email' => "$name@example.com", 'public' => $public, 'role' => 'admin'];

        // Types created here have to be used by the same schema, so it isn't built from the config
        GraphQL::addSchema('default', GraphQL::buildSchemaFromConfig([
            'query' => [
                'person' => [
                    'type' => GraphQL::type('Person'),
                    'args' => ['name' => ['type' => Type::string(), 'directives' => [TrimDirective::class, [SinceDirective::class, ['version' => '1.1']]]]],
                    'resolve' => static fn (mixed $root, array $args): array => $person($args['name'] ?? 'ada'),
                ],
                'people' => ['type' => GraphQL::type('[Person]'), 'resolve' => static fn (): array => [$person('ada'), $person('bob', false)]],
                'secret' => ['type' => GraphQL::type('Secret'), 'resolve' => static fn (): array => ['code' => '1234']],
                'tags' => ['type' => GraphQL::type('[Tag]'), 'resolve' => static fn (): array => [['name' => 'php', 'slug' => 'php-lang']]],
                'search' => ['type' => GraphQL::type('[SearchResult]'), 'args' => ['input' => ['type' => GraphQL::type('SearchInput')]], 'resolve' => static fn (): array => []],
                'echo' => ['type' => Type::string(), 'args' => [
                    'text' => ['type' => Type::string()],
                    'person' => ['type' => GraphQL::type('PersonInput')],
                    'search' => ['type' => GraphQL::type('SearchInput')],
                ], 'resolve' => $json],
                'code' => ['type' => GraphQL::type('Code'), 'args' => ['value' => ['type' => GraphQL::type('Code')]], 'resolve' => static fn (mixed $root, array $args): string => $args['value']],
            ],
            'mutation' => ['rename' => new class extends Mutation {
                protected $attributes = ['name' => 'rename'];

                public function type(): Type
                {
                    return Type::string();
                }

                public function args(): array
                {
                    return ['name' => ['type' => Type::string(), 'rules' => ['max:5'], 'directives' => [TrimDirective::class]]];
                }

                /**
                 * @param array<string,string> $args
                 */
                public function resolve(mixed $root, array $args): string
                {
                    return $args['name'];
                }
            }],
            'subscription' => ['ping' => new class extends Query {
                protected $attributes = ['name' => 'ping'];

                public function type(): Type
                {
                    return Type::string();
                }

                public function resolve(): string
                {
                    return 'pong';
                }
            }],
            // Only those clients use in their operations
            'directives' => [UpperDirective::class, TrimDirective::class, TimingDirective::class],
            // Directives of the schema itself
            'schema_directives' => [[SinceDirective::class, ['version' => '1.0']]],
        ]));
    }

    /**
     * @param array<string,mixed>|null $variables
     * @return array<string,mixed>
     */
    private function execute(string $query, ?array $variables = null): array
    {
        $result = GraphQL::query($query, $variables);

        foreach ($result['errors'] ?? [] as $index => $error) {
            $result['errors'][$index] = ['message' => $error['message'], 'path' => $error['path'] ?? null];
        }

        return $result;
    }

    /**
     * @param array<string,mixed> $expected
     */
    #[DataProvider('dataForValueDirective')]
    public function testValueDirective(string $query, array $expected): void
    {
        self::assertSame(['data' => $expected], $this->execute($query));
    }

    /**
     * @return array<string,array{string,array<string,mixed>}>
     */
    public static function dataForValueDirective(): array
    {
        return [
            'FIELD: a client uses it on a field' => [
                '{ person { name @upper } }',
                ['person' => ['name' => 'ADA']],
            ],
            'INLINE_FRAGMENT: applies to the fields directly within the fragment' => [
                '{ person { ... @upper { name } id } }',
                ['person' => ['name' => 'ADA', 'id' => 'ada']],
            ],
            'FRAGMENT_SPREAD: applies to the fields of the fragment, where it is spread' => [
                '{ person { ...Names @upper } } fragment Names on Person { name }',
                ['person' => ['name' => 'ADA']],
            ],
            'FRAGMENT_DEFINITION: applies to the fields of the fragment, wherever it is spread' => [
                '{ person { ...Names } } fragment Names on Person @upper { name }',
                ['person' => ['name' => 'ADA']],
            ],
            'FIELD_DEFINITION: the schema uses it on a field, so it always applies' => [
                '{ person { nickname } }',
                ['person' => ['nickname' => 'ADA']],
            ],
            'OBJECT: the schema uses it on a type, so it applies to all of its fields' => [
                '{ tags { name slug } }',
                ['tags' => [['name' => 'PHP', 'slug' => 'PHP-LANG']]],
            ],
            'SCALAR: the schema uses it on a scalar, so it applies to all of its values' => [
                '{ code(value: "ab12") }',
                ['code' => 'AB12'],
            ],
        ];
    }

    /**
     * @param array<string,mixed> $expected
     */
    #[DataProvider('dataForFieldDirective')]
    public function testFieldDirective(string $query, array $expected): void
    {
        self::assertSame($expected, $this->execute($query));
    }

    /**
     * @return array<string,array{string,array<string,mixed>}>
     */
    public static function dataForFieldDirective(): array
    {
        return [
            'FIELD_DEFINITION: only the field the user may not see is null' => [
                '{ people { name email } }',
                [
                    'errors' => [['message' => 'Unauthorized', 'path' => ['people', 1, 'email']]],
                    'data' => ['people' => [['name' => 'ada', 'email' => 'ada@example.com'], ['name' => 'bob', 'email' => null]]],
                ],
            ],
            'OBJECT: applies to all fields of the type' => [
                '{ secret { code } }',
                [
                    'errors' => [['message' => 'Unauthorized', 'path' => ['secret', 'code']]],
                    'data' => ['secret' => ['code' => null]],
                ],
            ],
        ];
    }

    /**
     * @param array<string,mixed> $expected
     * @param array<string,mixed>|null $variables
     */
    #[DataProvider('dataForInputDirective')]
    public function testInputDirective(string $query, array $expected, ?array $variables = null): void
    {
        self::assertSame(['data' => $expected], $this->execute($query, $variables));
    }

    /**
     * @return array<string,array{0:string,1:array<string,mixed>,2?:array<string,mixed>}>
     */
    public static function dataForInputDirective(): array
    {
        return [
            'VARIABLE_DEFINITION: a client uses it on a variable' => [
                'query ($text: String @trim) { echo(text: $text) }',
                ['echo' => '{"text":"hi"}'],
                ['text' => '  hi  '],
            ],
            'ARGUMENT_DEFINITION: the schema uses it on an argument' => [
                '{ person(name: "  ada  ") { name } }',
                ['person' => ['name' => 'ada']],
            ],
            'ARGUMENT_DEFINITION: the validation rules get the changed value' => [
                'mutation { rename(name: "  ada  ") }',
                ['rename' => 'ada'],
            ],
            'INPUT_FIELD_DEFINITION: the schema uses it on a field of an input type' => [
                '{ echo(search: {text: "  a  ", raw: "  b  "}) }',
                ['echo' => '{"search":{"text":"a","raw":"  b  "}}'],
            ],
            'INPUT_OBJECT: the schema uses it on an input type, so it gets the whole value' => [
                '{ echo(person: {name: "  ada  ", email: "  ada@example.com  "}) }',
                ['echo' => '{"person":{"name":"ada","email":"ada@example.com"}}'],
            ],
            'INPUT_OBJECT: also within variables' => [
                'query ($person: PersonInput) { echo(person: $person) }',
                ['echo' => '{"person":{"name":"ada"}}'],
                ['person' => ['name' => '  ada  ']],
            ],
            'SCALAR: the schema uses it on a scalar, so it applies to all of its input values' => [
                '{ code(value: "  ab12  ") }',
                ['code' => 'AB12'],
            ],
        ];
    }

    /**
     * @param array<string,mixed> $expected
     */
    #[DataProvider('dataForOperationDirective')]
    public function testOperationDirective(string $query, array $expected): void
    {
        $result = $this->execute($query);

        self::assertSame($expected, $result['data']);
        self::assertIsFloat($result['extensions']['durationMs']);
    }

    /**
     * @return array<string,array{string,array<string,mixed>}>
     */
    public static function dataForOperationDirective(): array
    {
        return [
            'QUERY' => ['query @timing { person { name } }', ['person' => ['name' => 'ada']]],
            'MUTATION' => ['mutation @timing { rename(name: "bob") }', ['rename' => 'bob']],
            'SUBSCRIPTION' => ['subscription @timing { ping }', ['ping' => 'pong']],
        ];
    }

    /**
     * @param Closure(Schema): (string|null) $description
     */
    #[DataProvider('dataForSchemaDirective')]
    public function testSchemaDirective(Closure $description, string $expected): void
    {
        self::assertSame($expected, $description(GraphQL::schema()));
    }

    /**
     * @return array<string,array{Closure(Schema): (string|null),string}>
     */
    public static function dataForSchemaDirective(): array
    {
        $type = static fn (Schema $schema, string $name): mixed => $schema->getType($name);
        $description = static fn (Schema $schema, string $name): ?string => $schema->getType($name)->description ?? null;

        return [
            'SCHEMA' => [static fn (Schema $schema): ?string => $schema->description, 'Available since 1.0.'],
            'SCALAR' => [static fn (Schema $schema): ?string => $description($schema, 'Code'), 'Available since 1.0.'],
            'OBJECT' => [static fn (Schema $schema): ?string => $description($schema, 'Person'), 'Available since 1.0.'],
            'FIELD_DEFINITION' => [static function (Schema $schema) use ($type): ?string {
                /** @var ObjectType $person */
                $person = $type($schema, 'Person');

                return $person->getField('nickname')->description;
            }, 'Available since 1.1.'],
            'ARGUMENT_DEFINITION' => [static fn (Schema $schema): ?string => $schema->getQueryType()?->getField('person')->getArg('name')?->description, 'Available since 1.1.'],
            'INTERFACE' => [static fn (Schema $schema): ?string => $description($schema, 'Node'), 'Available since 1.0.'],
            'UNION' => [static fn (Schema $schema): ?string => $description($schema, 'SearchResult'), 'Available since 1.3.'],
            'ENUM' => [static fn (Schema $schema): ?string => $description($schema, 'Role'), 'Available since 1.0.'],
            'ENUM_VALUE' => [static function (Schema $schema) use ($type): ?string {
                /** @var GraphqlEnumType $role */
                $role = $type($schema, 'Role');

                return $role->getValue('ADMIN')?->description;
            }, 'Available since 1.4.'],
            'INPUT_OBJECT' => [static fn (Schema $schema): ?string => $description($schema, 'PersonInput'), 'Available since 1.0.'],
            'INPUT_FIELD_DEFINITION' => [static function (Schema $schema) use ($type): ?string {
                /** @var InputObjectType $search */
                $search = $type($schema, 'SearchInput');

                return $search->getField('text')->description;
            }, 'Available since 1.3.'],
            'DIRECTIVE_DEFINITION' => [static fn (Schema $schema): ?string => $schema->getDirective('timing')?->description, 'Adds the duration of the execution to the extensions of the response. Available since 1.2.'],
        ];
    }

    public function testOnlyRegisteredDirectivesCanBeUsedByClients(): void
    {
        $names = array_map(static fn ($directive): string => $directive->name, GraphQL::schema()->getDirectives());

        // `@can` and `@since` work within the schema without being registered
        self::assertSame(['include', 'skip', 'deprecated', 'oneOf', 'upper', 'trim', 'timing'], array_values(array_intersect($names, ['include', 'skip', 'deprecated', 'oneOf', 'upper', 'trim', 'timing', 'can', 'since'])));
        self::assertSame('Unknown directive "@can".', $this->execute('{ person { name @can(ability: "view-email") } }')['errors'][0]['message']);
    }

    public function testDirectivesAreCombined(): void
    {
        // The value of `email` passes `@can` of the schema, then `@upper` of the query
        self::assertSame(['data' => ['person' => ['email' => 'ADA@EXAMPLE.COM']]], $this->execute('{ person { email @upper } }'));
    }
}
