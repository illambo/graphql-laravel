<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Unit;

use GraphQL\Type\Definition\Type;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\Query;
use Rebing\GraphQL\Support\Type as GraphQLType;
use Rebing\GraphQL\Tests\Support\Objects\ExamplesQuery;
use Rebing\GraphQL\Tests\TestCase;

/**
 * Long-running processes may have to deal with operations for different schemas.
 */
class MultipleSchemasTest extends TestCase
{
    private const QUERY = '{ examples { ...F } } fragment F on Example { test }';

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $renamed = new class extends GraphQLType {
            protected $attributes = ['name' => 'Example'];

            public function fields(): array
            {
                return ['renamed' => ['type' => Type::string(), 'resolve' => static fn (array $root): string => $root['test']]];
            }
        };

        $nested = new class extends Query {
            protected $attributes = ['name' => 'nested'];

            public function type(): Type
            {
                return GraphQL::type('Example');
            }

            /**
             * @return array<string,mixed>
             */
            public function resolve(): array
            {
                return GraphQL::query('{ examples { test } }')['data']['examples'][0];
            }
        };

        $schema = ['query' => ['examples' => ExamplesQuery::class]];

        $app['config']->set('graphql.schemas', [
            'default' => $schema,
            'other' => $schema,
            'renamed' => $schema + ['types' => ['Example' => $renamed, 'RenamedExample' => $renamed]],
            'nested' => ['query' => [$nested]],
        ]);
    }

    public function testAlternatingSchemas(): void
    {
        // Built, but without having loaded any type yet
        GraphQL::schema('default');
        GraphQL::schema('other');

        foreach (['default', 'other', 'default', 'other'] as $schema) {
            self::assertSame(['data' => ['examples' => $this->data]], GraphQL::query(self::QUERY, null, ['schema' => $schema]), $schema);
        }
    }

    public function testSchemaKeepsItsTypesDespiteSameName(): void
    {
        GraphQL::schema('default');
        GraphQL::schema('renamed');

        $query = '{ examples { renamed } }';

        self::assertArrayHasKey('errors', GraphQL::query($query));
        self::assertArrayNotHasKey('errors', GraphQL::query($query, null, ['schema' => 'renamed']));
        self::assertArrayHasKey('errors', GraphQL::query($query));
    }

    public function testOwnTypesDoNotReachSchemasBuiltLater(): void
    {
        GraphQL::schema('renamed');

        self::assertSame(['data' => ['examples' => $this->data]], GraphQL::query(self::QUERY));
        self::assertArrayNotHasKey('errors', GraphQL::query('{ examples { renamed } }', null, ['schema' => 'renamed']));
    }

    public function testOwnTypesAreNotTakenAlongToAnotherSchema(): void
    {
        GraphQL::schema('default');
        GraphQL::schema('renamed');
        self::assertArrayHasKey('RenamedExample', GraphQL::getTypes());

        GraphQL::schema('default');

        self::assertArrayNotHasKey('RenamedExample', GraphQL::getTypes());
    }

    public function testResolverExecutingAnotherSchema(): void
    {
        self::assertSame(
            ['data' => ['nested' => $this->data[0]]],
            GraphQL::query('{ nested { test } }', null, ['schema' => 'nested']),
        );
    }

    public function testInactiveSchemaIsReplaced(): void
    {
        GraphQL::query(self::QUERY, null, ['schema' => 'other']);
        GraphQL::query(self::QUERY);

        GraphQL::addSchema('other', GraphQL::buildSchemaFromConfig(['query' => ['examples' => ExamplesQuery::class]]));

        self::assertArrayNotHasKey('errors', GraphQL::query(self::QUERY, null, ['schema' => 'other']));
    }

    public function testClearedSchemaIsRebuilt(): void
    {
        $schema = GraphQL::schema('default');
        GraphQL::schema('other');
        $this->app->make('graphql')->clearSchema('default');

        self::assertNotSame($schema, GraphQL::schema('default'));
        self::assertArrayNotHasKey('errors', GraphQL::query(self::QUERY));
        self::assertArrayNotHasKey('errors', GraphQL::query(self::QUERY, null, ['schema' => 'other']));
    }
}
