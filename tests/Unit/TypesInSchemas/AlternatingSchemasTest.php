<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Unit\TypesInSchemas;

use GraphQL\Type\Definition\Type as GraphQLType;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\InputType;
use Rebing\GraphQL\Tests\TestCase;

/**
 * Long-running processes may have to deal with operations for different schemas.
 */
class AlternatingSchemasTest extends TestCase
{
    private const QUERY = '{ query { ...F } } fragment F on Type { name }';
    private const RESULT = ['data' => ['query' => ['name' => 'example from schema one']]];

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('graphql.types', [SchemaOne\Type::class]);
        $app['config']->set('graphql.schemas', [
            'default' => ['query' => [SchemaOne\Query::class]],
            'other' => ['query' => [SchemaOne\Query::class]],
            'own_type' => ['query' => [SchemaTwo\Query::class], 'types' => [SchemaTwo\Type::class]],
        ]);
    }

    public function testSchemasUsingTheSameType(): void
    {
        // Built, but without having loaded all types yet
        GraphQL::schema('default');
        GraphQL::schema('other');

        foreach (['default', 'other', 'default', 'other'] as $schema) {
            self::assertSame(self::RESULT, GraphQL::query(self::QUERY, null, ['schema' => $schema]), $schema);
        }
    }

    public function testSchemaWithItsOwnTypeOfTheSameName(): void
    {
        $ownResult = ['data' => ['query' => ['title' => 'example from schema two']]];

        for ($i = 0; $i < 2; $i++) {
            self::assertSame($ownResult, GraphQL::query('{ query { title } }', null, ['schema' => 'own_type']));
            self::assertSame(SchemaTwo\Type::class, GraphQL::getTypes()['Type']);

            self::assertSame(self::RESULT, GraphQL::query(self::QUERY));
            self::assertSame(SchemaOne\Type::class, GraphQL::getTypes()['Type']);
        }
    }

    public function testResolverExecutingAnotherSchema(): void
    {
        $query = new class extends SchemaOne\Query {
            public function resolve(): mixed
            {
                return GraphQL::query('{ query { name } }', null, ['schema' => 'other'])['data']['query'];
            }
        };
        $this->app['config']->set('graphql.schemas.nested', ['query' => [$query]]);

        // No fragment, which would load the type before the resolver is called
        self::assertSame(self::RESULT, GraphQL::query('{ query { name } }', null, ['schema' => 'nested']));
    }

    public function testResolverOnlyFetchingAnotherSchema(): void
    {
        $query = new class extends SchemaOne\Query {
            public function resolve(): mixed
            {
                GraphQL::schema('own_type');

                return parent::resolve();
            }
        };
        $this->app['config']->set('graphql.schemas.nested', ['query' => [$query]]);

        // Whether the other schema has to be built or not
        for ($i = 0; $i < 2; $i++) {
            self::assertSame(self::RESULT, GraphQL::query('{ query { name } }', null, ['schema' => 'nested']));
        }
    }

    public function testValidationUsesTheRulesOfTheSchema(): void
    {
        $query = new class extends SchemaOne\Query {
            public function args(): array
            {
                return ['input' => ['type' => GraphQL::type('Input')]];
            }
        };

        foreach (['strict' => ['email'], 'loose' => []] as $schema => $rules) {
            $input = new class($rules) extends InputType {
                protected $attributes = ['name' => 'Input'];

                /**
                 * @param list<string> $rules
                 */
                public function __construct(private array $rules)
                {
                }

                public function fields(): array
                {
                    return ['mail' => ['type' => GraphQLType::string(), 'rules' => $this->rules]];
                }
            };
            $this->app['config']->set("graphql.schemas.$schema", ['query' => [$query], 'types' => ['Input' => $input]]);
            GraphQL::schema($schema);
        }

        $result = GraphQL::query('{ query(input: {mail: "invalid"}) { name } }', null, ['schema' => 'strict']);
        self::assertSame('validation', $result['errors'][0]['message'] ?? null);
    }

    public function testReplacingAnInactiveSchema(): void
    {
        GraphQL::schema('other');
        GraphQL::schema('default');

        GraphQL::addSchema('other', GraphQL::buildSchemaFromConfig(['query' => [SchemaOne\Query::class]]));

        self::assertSame(self::RESULT, GraphQL::query(self::QUERY, null, ['schema' => 'other']));
    }

    public function testAddingAndClearingATypeReachesInactiveSchemas(): void
    {
        GraphQL::schema('default');
        GraphQL::schema('other');

        GraphQL::addType(SchemaTwo\Type::class, 'Late');
        GraphQL::schema('default');
        self::assertArrayHasKey('Late', GraphQL::getTypes());

        GraphQL::clearType('Late');
        GraphQL::schema('other');
        self::assertArrayNotHasKey('Late', GraphQL::getTypes());

        GraphQL::clearTypes();
        GraphQL::schema('default');
        self::assertSame([], GraphQL::getTypes());
    }
}
