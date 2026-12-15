<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Database\SubscriptionTests;

use GraphQL\Type\Definition\Type;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Rebing\GraphQL\Support\EnumType;
use Rebing\GraphQL\Support\Field;
use Rebing\GraphQL\Tests\Support\Objects\ExamplesQuery;
use Rebing\GraphQL\Tests\TestCaseDatabase;

abstract class SubscriptionTestCase extends TestCaseDatabase
{
    protected const QUERY = 'subscription ($id: Int!, $status: SubscriptionStatus) { postUpdated(id: $id, status: $status) { id title status } }';

    protected const POST = ['id' => 5, 'title' => 'Hello', 'status' => 2];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        PostUpdatedSubscription::$authorize = null;
        PostUpdatedSubscription::$users = [];

        // Not a `Subscription`
        $legacy = new class extends Field {
            protected $attributes = ['name' => 'legacy'];

            public function type(): Type
            {
                return Type::string();
            }

            public function resolve(mixed $root): string
            {
                return get_debug_type($root);
            }
        };

        $status = new class extends EnumType {
            protected $attributes = [
                'name' => 'SubscriptionStatus',
                // The internal values differ on purpose from the names
                'values' => ['DRAFT' => 1, 'PUBLISHED' => 2],
            ];
        };

        $schema = [
            'query' => [ExamplesQuery::class],
            'subscription' => [PostUpdatedSubscription::class, PingSubscription::class, $legacy],
        ];

        $app['config']->set('app.key', str_repeat('k', 32));
        $app['config']->set('app.debug', false);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('graphql.schemas', ['default' => $schema]);
        $app['config']->set('graphql.types', [
            ...$app['config']->get('graphql.types'),
            SubscriptionPostType::class,
            $status,
        ]);
        $app['config']->set('graphql.subscriptions.driver', 'sse');
        // Deliver what's available and end the response; a string as if set via `env()`
        $app['config']->set('graphql.subscriptions.drivers.sse.max_duration', '0');
    }

    /**
     * @param array<string,mixed>|null $variables
     */
    protected function subscribe(string $query = self::QUERY, ?array $variables = ['id' => 5], string $accept = 'text/event-stream'): TestResponse
    {
        return $this->postJson('/graphql', ['query' => $query, 'variables' => $variables], ['Accept' => $accept]);
    }

    /**
     * @return list<array{string,mixed}> Name and decoded data of each event
     */
    protected function events(TestResponse $response): array
    {
        self::assertSame('text/event-stream; charset=utf-8', $response->headers->get('Content-Type'));

        $events = [];

        foreach (array_filter(explode("\n\n", $response->streamedContent())) as $message) {
            if (':' === $message) {
                continue;
            }

            [$event, $data] = explode("\ndata: ", $message);
            self::assertStringStartsWith('event: ', $event);
            self::assertStringNotContainsString("\n", $data);
            $events[] = [substr($event, 7), '' === $data ? null : \Safe\json_decode($data, true)];
        }

        return $events;
    }

    protected function user(string $name): User
    {
        $id = DB::table('users')->insertGetId(['name' => $name]);

        return User::query()->findOrFail($id);
    }
}
