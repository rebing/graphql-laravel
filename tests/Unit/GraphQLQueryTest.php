<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Unit;

use GraphQL\Executor\Executor;
use GraphQL\Utils\SchemaPrinter;
use Rebing\GraphQL\Support\DirectiveExecutor;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Tests\Support\Objects\ExampleProseInstanceQuery;
use Rebing\GraphQL\Tests\Support\Objects\ExamplesQuery;
use Rebing\GraphQL\Tests\TestCase;

class GraphQLQueryTest extends TestCase
{
    public function testQueryAndReturnResult(): void
    {
        $result = GraphQL::queryAndReturnResult($this->queries['examples']);

        self::assertObjectHasProperty('data', $result);

        self::assertEquals($result->data, [
            'examples' => $this->data,
        ]);
    }

    public function testQuery(): void
    {
        $resultArray = GraphQL::query($this->queries['examples']);
        $result = GraphQL::queryAndReturnResult($this->queries['examples']);

        self::assertArrayHasKey('data', $resultArray);
        self::assertEquals($resultArray['data'], $result->data);
    }

    public function testQueryAndReturnResultWithVariables(): void
    {
        $result = GraphQL::queryAndReturnResult($this->queries['examplesWithVariables'], [
            'index' => 0,
        ]);

        self::assertObjectHasProperty('data', $result);
        self::assertCount(0, $result->errors);
        self::assertEquals($result->data, [
            'examples' => [
                $this->data[0],
            ],
        ]);
    }

    public function testQueryAndReturnResultWithFilterVariables(): void
    {
        $result = GraphQL::queryAndReturnResult($this->queries['examplesWithFilterVariables'], [
            'filter' => [
                'test' => 'Example 1',
            ],
        ]);

        self::assertObjectHasProperty('data', $result);
        // When XDebug is used with breaking on exceptions the real error will
        // be visible in case the recursion for getInputTypeRules runs away.
        // GraphQL\Error\Error: Maximum function nesting level of '256' reached, aborting!
        self::assertCount(0, $result->errors);
        self::assertEquals($result->data, [
            'examplesFiltered' => [
                $this->data[0],
            ],
        ]);
    }

    public function testQueryAndReturnResultWithAuthorize(): void
    {
        $result = $this->httpGraphql($this->queries['examplesWithAuthorize'], [
            'expectErrors' => true,
        ]);
        self::assertNull($result['data']['examplesAuthorize']);
        self::assertEquals('Unauthorized', $result['errors'][0]['message']);
    }

    public function testQueryAndReturnResultWithCustomAuthorizeMessage(): void
    {
        $result = $this->httpGraphql($this->queries['examplesWithAuthorizeMessage'], [
            'expectErrors' => true,
        ]);
        self::assertNull($result['data']['examplesAuthorizeMessage']);
        self::assertEquals('You are not authorized to perform this action', $result['errors'][0]['message']);
    }

    /**
     * If an error was encountered before execution begins, the data entry should not be present in the result.
     */
    public function testQueryWithError(): void
    {
        $result = $this->httpGraphql($this->queries['examplesWithError'], [
            'expectErrors' => true,
        ]);

        self::assertArrayHasKey('errors', $result);
        self::assertCount(1, $result['errors']);
        self::assertArrayHasKey('message', $result['errors'][0]);
        self::assertArrayHasKey('locations', $result['errors'][0]);
    }

    public function testQueryWithValidationError(): void
    {
        $result = $this->httpGraphql($this->queries['examplesWithValidation'], [
            'expectErrors' => true,
        ]);

        $expected = [
            'errors' => [
                [
                    'message' => 'validation',
                    'extensions' => [
                        'category' => 'validation',
                        'validation' => [
                            'test_validation.args.index' => [
                                'The test validation.args.index field is required.',
                            ],
                        ],
                    ],
                    'locations' => [
                        [
                            'line' => 2,
                            'column' => 13,
                        ],
                    ],
                    'path' => [
                        'examples',
                    ],
                ],
            ],
            'data' => [
                'examples' => null,
            ],
        ];
        self::assertEquals($expected, $result);
    }

    public function testQueryWithValidation(): void
    {
        $result = $this->httpGraphql($this->queries['examplesWithValidation'], [
            'variables' => [
                'index' => 0,
            ],
        ]);

        self::assertArrayHasKey('data', $result);
        self::assertArrayNotHasKey('errors', $result);
    }

    public function testCustomDefaultFieldResolverStaticClass(): void
    {
        $this->app['config']->set('graphql.defaultFieldResolver', [static::class, 'exampleDefaultFieldResolverForTest']);

        $schema = GraphQL::buildSchemaFromConfig([
            'query' => [
                'examplesCustom' => ExamplesQuery::class,
            ],
        ]);
        GraphQL::addSchema('default', $schema);

        $result = GraphQL::queryAndReturnResult($this->queries['examplesCustom']);

        $expectedDataResult = [
            'examplesCustom' => [
                [
                    'test' => 'defaultFieldResolver static method value',
                ],
                [
                    'test' => 'defaultFieldResolver static method value',
                ],
                [
                    'test' => 'defaultFieldResolver static method value',
                ],
            ],
        ];
        self::assertSame($expectedDataResult, $result->data);
        self::assertCount(0, $result->errors);
    }

    public static function exampleDefaultFieldResolverForTest(): string
    {
        return 'defaultFieldResolver static method value';
    }

    public function testCustomDefaultFieldResolverClosure(): void
    {
        $this->app['config']->set('graphql.defaultFieldResolver', function () {
            return 'defaultFieldResolver closure value';
        });

        $schema = GraphQL::buildSchemaFromConfig([
            'query' => [
                'examplesCustom' => ExamplesQuery::class,
            ],
        ]);
        GraphQL::addSchema('default', $schema);

        $result = GraphQL::queryAndReturnResult($this->queries['examplesCustom']);

        $expectedDataResult = [
            'examplesCustom' => [
                [
                    'test' => 'defaultFieldResolver closure value',
                ],
                [
                    'test' => 'defaultFieldResolver closure value',
                ],
                [
                    'test' => 'defaultFieldResolver closure value',
                ],
            ],
        ];
        self::assertSame($expectedDataResult, $result->data);
        self::assertCount(0, $result->errors);
    }

    public function testPrintSchema(): void
    {
        $schema = GraphQL::buildSchemaFromConfig([
            'query' => [
                'examplesCustom' => ExamplesQuery::class,
            ],
        ]);

        $gql = SchemaPrinter::doPrint($schema);

        $queryFragment = 'type Query {
  examplesCustom(index: Int): [Example]
}';

        self::assertStringContainsString($queryFragment, $gql);
    }

    public function testQueryCanBeSetAsInstance(): void
    {
        $schema = GraphQL::buildSchemaFromConfig([
            'query' => [
                new ExampleProseInstanceQuery('A simple prose'),
                'loremIpsum' => new ExampleProseInstanceQuery('Lorem ipsum dolor sit amet'),
            ],
        ]);
        GraphQL::addSchema('default', $schema);

        $result = GraphQL::queryAndReturnResult($this->queries['exampleProse']);
        $expectedDataResult = ['exampleProse' => 'A simple prose'];
        self::assertSame($expectedDataResult, $result->data);
        self::assertCount(0, $result->errors);

        $result = GraphQL::queryAndReturnResult($this->queries['exampleProseRenamed']);
        $expectedDataResult = ['loremIpsum' => 'Lorem ipsum dolor sit amet'];
        self::assertSame($expectedDataResult, $result->data);
        self::assertCount(0, $result->errors);
    }

    /**
     * The executor of directives extends the one of webonyx/graphql-php, so it must not change the results.
     * Guards against changes to webonyx/graphql-php.
     */
    public function testDirectiveExecutorGivesTheSameResults(): void
    {
        $queries = [
            [$this->queries['examples'], null],
            [$this->queries['examplesWithVariables'], ['index' => 0]],
            [$this->queries['examplesWithFilterVariables'], ['filter' => ['test' => 'Example 1']]],
            [$this->queries['examplesWithAuthorize'], null],
            [$this->queries['examplesWithValidation'], null],
            [$this->queries['exampleMiddleware'], ['index' => 0]],
            [
                'query ($index: Int, $skip: Boolean!) {
                    a: examples(index: $index) { test }
                    ...F @include(if: true)
                    ... on Query { c: examples { ... on Example { test @skip(if: $skip) } } }
                }
                fragment F on Query { b: examples { first: test second: test @include(if: false) } }',
                ['index' => 1, 'skip' => false],
            ],
        ];
        $run = static function (array $query): array {
            $result = GraphQL::query(...$query);

            foreach ($result['errors'] ?? [] as $index => $error) {
                unset($result['errors'][$index]['extensions']['trace'], $result['errors'][$index]['extensions']['file'], $result['errors'][$index]['extensions']['line']);
            }

            return $result;
        };
        $expected = array_map($run, $queries);
        $factory = Executor::getImplementationFactory();
        Executor::setImplementationFactory([DirectiveExecutor::class, 'create']);

        try {
            $actual = array_map($run, $queries);
        } finally {
            Executor::setImplementationFactory($factory);
        }

        self::assertSame($expected, $actual);
        self::assertSame([], array_filter($expected, static fn (array $result): bool => empty($result['data'])), 'All queries have to be executed');
    }
}
