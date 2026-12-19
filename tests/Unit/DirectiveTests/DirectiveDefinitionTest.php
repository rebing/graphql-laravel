<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Unit\DirectiveTests;

use GraphQL\Language\AST\Node;
use GraphQL\Language\DirectiveLocation;
use GraphQL\Type\Definition\CustomScalarType;
use GraphQL\Type\Definition\EnumType as GraphqlEnumType;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ScalarType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Introspection;
use GraphQL\Validator\DocumentValidator;
use GraphQL\Validator\Rules\DisableIntrospection;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Rebing\GraphQL\Support\Contracts\TypeConvertible;
use Rebing\GraphQL\Support\Contracts\ValueDirective;
use Rebing\GraphQL\Support\Directive;
use Rebing\GraphQL\Support\EnumType;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\InputType;
use Rebing\GraphQL\Support\InterfaceType;
use Rebing\GraphQL\Support\Type as GraphQLType;
use Rebing\GraphQL\Support\UnionType;
use Rebing\GraphQL\Tests\Support\Directives\ExampleDirective;

/**
 * How directives are defined and applied while the schema is built.
 */
class DirectiveDefinitionTest extends DirectiveTestCase
{
    public function testIntrospection(): void
    {
        /** @var DisableIntrospection $rule */
        $rule = DocumentValidator::getRule(DisableIntrospection::class);
        $rule->setEnabled(DisableIntrospection::DISABLED);

        $result = GraphQL::query(Introspection::getIntrospectionQuery());

        self::assertSame([], array_column($result['errors'] ?? [], 'message'));
        $directives = array_column($result['data']['__schema']['directives'], null, 'name');
        self::assertSame(array_values(DirectiveLocation::LOCATIONS), $directives['suffix']['locations']);
        self::assertSame('DIRECTIVE_DEFINITION?', $directives['repeatable']['description']);
    }

    public function testSchemaDefinitions(): void
    {
        $directives = [SuffixDirective::class];
        $register = static function (string $name, object $type): void {
            GraphQL::addType($type, $name);
        };

        $register('Object', new class extends GraphQLType {
            protected $attributes = ['name' => 'Object', 'directives' => [[SuffixDirective::class, ['text' => '2']]]];

            public function fields(): array
            {
                return [
                    'plain' => ['type' => Type::string()],
                    'field' => ['type' => Type::string(), 'directives' => [[SuffixDirective::class, ['text' => '1']]]],
                    'scalar' => ['type' => GraphQL::type('Scalar'), 'args' => [
                        'scalar' => ['type' => GraphQL::type('Scalar')],
                        'arg' => ['type' => Type::string(), 'directives' => [SuffixDirective::class]],
                        'input' => ['type' => GraphQL::type('Input')],
                    ], 'resolve' => static fn (mixed $root, array $args): string => \Safe\json_encode($args)],
                ];
            }
        });
        $register('Input', new class extends InputType {
            protected $attributes = ['name' => 'Input', 'directives' => [[SuffixDirective::class, ['text' => '2']]]];

            public function fields(): array
            {
                return [
                    'field' => ['type' => Type::string(), 'directives' => [[SuffixDirective::class, ['text' => '1']]]],
                    'plain' => ['type' => Type::string()],
                ];
            }
        });
        $register('Enum', new class extends EnumType {
            protected $attributes = ['name' => 'Enum', 'directives' => [SuffixDirective::class], 'values' => [
                'A' => ['value' => 'a', 'directives' => [SuffixDirective::class]],
                'B' => 'b',
            ]];
        });
        $register('Interface', new class extends InterfaceType {
            protected $attributes = ['name' => 'Interface', 'directives' => [SuffixDirective::class]];

            public function fields(): array
            {
                return ['plain' => ['type' => Type::string()]];
            }
        });
        $register('Union', new class extends UnionType {
            protected $attributes = ['name' => 'Union', 'directives' => [SuffixDirective::class]];

            public function types(): array
            {
                return [GraphQL::type('Object')];
            }
        });
        $register('Scalar', new class implements TypeConvertible {
            public function toType(): Type
            {
                return new CustomScalarType(['name' => 'Scalar', 'directives' => [SuffixDirective::class]]); // @phpstan-ignore argument.type
            }
        });

        $seen = null;
        $schemaDirective = new class($seen) extends SuffixDirective {
            public function __construct(private mixed &$seen)
            {
                parent::__construct();
            }

            public function extend(array $config, array $directiveArgs, string $location): array
            {
                $this->seen = [$location, $config['query']->name];

                return $config;
            }
        };

        $schema = GraphQL::buildSchemaFromConfig([
            'query' => [
                'object' => ['type' => GraphQL::type('Object'), 'resolve' => static fn (): array => ['plain' => 'plain', 'field' => 'field']],
            ],
            'directives' => $directives,
            'schema_directives' => [$schemaDirective],
        ]);
        $schema->assertValid();
        GraphQL::addSchema('definitions', $schema);

        self::assertSame(['SCHEMA', 'Query'], $seen);

        foreach (['Object' => 'OBJECT2', 'Input' => 'INPUT_OBJECT2', 'Enum' => 'ENUM!', 'Interface' => 'INTERFACE!', 'Union' => 'UNION!', 'Scalar' => 'SCALAR!'] as $name => $description) {
            self::assertSame($description, $schema->getType($name)?->description, $name); // @phpstan-ignore property.notFound
        }

        /** @var ObjectType $object */
        $object = $schema->getType('Object');
        self::assertSame('FIELD_DEFINITION1', $object->getField('field')->description);
        self::assertSame('ARGUMENT_DEFINITION!', $object->getField('scalar')->getArg('arg')?->description);

        /** @var InputObjectType $input */
        $input = $schema->getType('Input');
        self::assertSame('INPUT_FIELD_DEFINITION1', $input->getField('field')->description);

        /** @var GraphqlEnumType $enum */
        $enum = $schema->getType('Enum');
        self::assertSame('ENUM_VALUE!', $enum->getValue('A')?->description);

        $query = 'query ($input: Input) { object { plain field @suffix(text: "3") scalar(scalar: "s", arg: "a", input: $input) } }';
        // The digits show the order: the field definition appends 1, the type 2 and the query 3.
        // Input values pass the input field (1) and the input type (2), and `!` comes from the argument and the scalar.
        $expected = ['plain' => 'plain2', 'field' => 'field123', 'scalar' => '{"scalar":"s!","arg":"a!","input":{"field":"f12","plain":"p2"}}2!'];
        self::assertSame(['data' => ['object' => $expected]], GraphQL::query($query, ['input' => ['field' => 'f', 'plain' => 'p']], ['schema' => 'definitions']));

        // Literals are handled separately by graphql-php
        $literal = str_replace(['query ($input: Input)', '$input'], ['', '{field: "f", plain: "p"}'], $query);
        self::assertSame(['data' => ['object' => $expected]], GraphQL::query($literal, null, ['schema' => 'definitions']));
    }

    /**
     * @param array<mixed> $directives
     */
    #[DataProvider('dataForInvalidDefinitions')]
    public function testInvalidDefinitions(array $directives, string $expected): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expected);

        GraphQL::buildSchemaFromConfig(['query' => ['name' => ['type' => Type::string(), 'directives' => $directives]]]);
    }

    /**
     * @return array<string,array{array<mixed>,string}>
     */
    public static function dataForInvalidDefinitions(): array
    {
        return [
            'a location the directive does not support' => [[[ReplaceDirective::class, ['by' => 'x']]], 'Directive "@replace" may not be used on FIELD_DEFINITION'],
            'a directive used twice without being repeatable' => [[SuffixDirective::class, SuffixDirective::class], 'Directive "@suffix" is not repeatable'],
            'an unknown argument' => [[[SuffixDirective::class, ['nope' => 1]]], 'Invalid arguments at @suffix: Field "nope" is not defined'],
            'an argument of the wrong type' => [[[SuffixDirective::class, ['text' => []]]], 'Invalid arguments at @suffix.text: String cannot represent'],
            'a required argument is missing' => [[new class extends SuffixDirective {
                protected $attributes = ['name' => 'required'];

                public function args(): array
                {
                    return ['text' => ['type' => Type::nonNull(Type::string())]];
                }
            }], 'Invalid arguments at @required: Field "text" of required type "String!" was not provided'],
            'a directive not extending Support\\Directive' => [[ExampleDirective::class], 'must be classes extending'],
            'a class that does not exist' => [['Nope'], 'must be classes extending'],
            'something that is not a directive' => [['a' => ['b' => 'c']], 'must be classes extending'],
        ];
    }

    public function testInvalidDirectivesKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The directives used on FIELD_DEFINITION must be an array, got string');

        GraphQL::buildSchemaFromConfig(['query' => ['name' => ['type' => Type::string(), 'directives' => 'x']]]);
    }

    public function testOverriddenToType(): void
    {
        GraphQL::addType(new class extends GraphQLType {
            protected $attributes = ['name' => 'Overridden'];

            public function toType(): Type
            {
                return new ObjectType(['name' => 'Overridden', 'directives' => [SuffixDirective::class], 'fields' => [
                    'field' => ['type' => Type::string(), 'directives' => [[SuffixDirective::class, ['text' => '1']]]],
                ]]);
            }
        }, 'Overridden');
        GraphQL::addSchema('overridden', GraphQL::buildSchemaFromConfig(['query' => [
            'object' => ['type' => GraphQL::type('Overridden'), 'resolve' => static fn (): array => ['field' => 'a']],
        ]]));

        self::assertSame(['data' => ['object' => ['field' => 'a1!']]], GraphQL::query('{ object { field } }', null, ['schema' => 'overridden']));
    }

    public function testTypeChangedByToTypeIsKept(): void
    {
        GraphQL::addType(new class extends GraphQLType {
            protected $attributes = ['name' => 'Changed'];

            public function fields(): array
            {
                return ['field' => ['type' => Type::string()]];
            }

            public function toType(): Type
            {
                /** @var ObjectType $type */
                $type = parent::toType();
                $type->description = 'changed';
                $type->resolveFieldFn = static fn (): string => 'custom'; // @phpstan-ignore assign.propertyType

                return $type;
            }
        }, 'Changed');

        /** @var ObjectType $type */
        $type = GraphQL::type('Changed');

        self::assertSame('changed', $type->description);
        self::assertNotNull($type->resolveFieldFn);
    }

    /**
     * @param array<string,mixed> $config
     */
    private function customObjectType(array $config): ObjectType
    {
        return new class($config + ['name' => 'Custom', 'fields' => ['field' => ['type' => Type::string()]]]) extends ObjectType {};
    }

    public function testCustomTypeIsKept(): void
    {
        $type = $this->customObjectType([]);
        $this->register($type);

        self::assertSame($type, GraphQL::type('Custom'));
    }

    public function testCustomTypeDoesNotIgnoreDirectives(): void
    {
        $this->register($this->customObjectType(['directives' => [SuffixDirective::class]]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Directives are not supported by the type');
        GraphQL::type('Custom');
    }

    public function testScalarWithoutParentConstructor(): void
    {
        $scalar = new class extends ScalarType implements TypeConvertible {
            public string $name = 'Simple';

            public function __construct()
            {
            }

            public function serialize($value)
            {
                return $value;
            }

            public function parseValue($value)
            {
                return $value;
            }

            public function parseLiteral(Node $valueNode, ?array $variables = null)
            {
                return null;
            }

            public function toType(): Type
            {
                return $this;
            }
        };
        GraphQL::addType($scalar, 'Simple');

        self::assertSame($scalar, GraphQL::type('Simple'));
    }

    public function testDirectivesOfDirectiveArguments(): void
    {
        $directive = new class extends SuffixDirective {
            public function args(): array
            {
                return ['text' => ['type' => Type::string(), 'directives' => [[SuffixDirective::class, ['text' => '?']]]]];
            }
        };

        $result = $this->queryObject('{ object { field } }', ['field' => ['type' => Type::string(), 'directives' => [[$directive, ['text' => '1']]]]]);

        self::assertSame('field1?', $result['data']['object']['field']);
        self::assertSame('ARGUMENT_DEFINITION?', $directive->args[0]->description);
    }

    public function testLazyDefinitions(): void
    {
        GraphQL::addType(new class extends InputType {
            protected $attributes = ['name' => 'LazyInput'];

            public function fields(): array
            {
                return ['field' => static fn (): array => ['type' => Type::string(), 'directives' => [SuffixDirective::class]]]; // @phpstan-ignore return.type
            }

            public function getFields(): array
            {
                return $this->fields();
            }
        }, 'LazyInput');
        GraphQL::addType(new class extends EnumType {
            public function attributes(): array
            {
                return ['name' => 'LazyEnum', 'values' => static fn (): array => ['A' => ['value' => 'a', 'directives' => [SuffixDirective::class]]]];
            }
        }, 'LazyEnum');

        /** @var GraphqlEnumType $enum */
        $enum = GraphQL::type('LazyEnum');
        self::assertSame('ENUM_VALUE!', $enum->getValue('A')?->description);

        $result = $this->queryObject('{ object { field(input: {field: "a"}) } }', ['field' => static fn (): array => [
            'type' => Type::string(),
            'args' => ['input' => ['type' => GraphQL::type('LazyInput')]],
            'resolve' => static fn (mixed $root, array $args): string => $args['input']['field'],
        ]]);
        self::assertSame('a!', $result['data']['object']['field']);
    }

    public function testSchemaDirectiveReplacesQuery(): void
    {
        $directive = new class extends SuffixDirective {
            public function extend(array $config, array $directiveArgs, string $location): array
            {
                return ['query' => new ObjectType(['name' => 'Query', 'fields' => [
                    'replaced' => ['type' => Type::string(), 'resolve' => static fn (): string => 'yes'],
                ]])] + $config;
            }
        };
        GraphQL::addSchema('replaced', GraphQL::buildSchemaFromConfig([
            'query' => ['name' => ['type' => Type::string()]],
            'schema_directives' => [$directive],
        ]));

        self::assertSame(['data' => ['replaced' => 'yes']], GraphQL::query('{ ... on Query { replaced } }', null, ['schema' => 'replaced']));
    }

    #[DataProvider('dataForMissingInterface')]
    public function testMissingInterface(string $location, string $expected): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("may be used on $location, so it has to implement $expected");

        new class($location) extends Directive implements ValueDirective {
            public function __construct(private string $location)
            {
                parent::__construct();
            }

            public function locations(): array
            {
                return [DirectiveLocation::FIELD, $this->location];
            }

            public function transform(mixed $value, array $directiveArgs): mixed
            {
                return $value;
            }
        };
    }

    /**
     * @return array<string,array{string,string}>
     */
    public static function dataForMissingInterface(): array
    {
        return [
            'operation' => [DirectiveLocation::QUERY, 'Rebing\\GraphQL\\Support\\Contracts\\OperationDirective'],
            'input' => [DirectiveLocation::VARIABLE_DEFINITION, 'Rebing\\GraphQL\\Support\\Contracts\\InputDirective'],
            'schema only' => [DirectiveLocation::ENUM, 'Rebing\\GraphQL\\Support\\Contracts\\SchemaDirective'],
            'input or schema' => [DirectiveLocation::ARGUMENT_DEFINITION, 'Rebing\\GraphQL\\Support\\Contracts\\InputDirective or Rebing\\GraphQL\\Support\\Contracts\\SchemaDirective'],
        ];
    }

    public function testDirectiveMustNotReferenceItself(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('must not reference itself');

        new class extends SuffixDirective {
            public function attributes(): array
            {
                return ['directives' => [self::class]];
            }
        };
    }
}
