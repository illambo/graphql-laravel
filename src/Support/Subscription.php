<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support;

use Closure;
use GraphQL\Type\Definition\ResolveInfo;
use Rebing\GraphQL\Error\AuthorizationError;
use Rebing\GraphQL\Support\Subscriptions\SubscriptionAccepted;
use Rebing\GraphQL\Support\Subscriptions\SubscriptionEvent;
use Rebing\GraphQL\Support\Subscriptions\SubscriptionManager;
use Rebing\GraphQL\Support\Subscriptions\SubscriptionOperation;

/**
 * A field of the `Subscription` root type.
 *
 * When a client subscribes, `authorize()` and the validation rules run with
 * `null` as root. Then, for each published event, the operation is executed with
 * the payload as root, unless `filter()` rejects it: `authorize()` runs again,
 * followed by `resolve()`, which is optional and defaults to returning the payload.
 */
abstract class Subscription extends Field
{
    /**
     * Publish an event to the subscribers of the given topic.
     *
     * Eloquent models are re-retrieved when the event is delivered; for deleted
     * models publish an array instead.
     */
    public static function publish(mixed $payload = null, string $topic = ''): void
    {
        app()->make(SubscriptionManager::class)->publish(static::class, $payload, $topic);
    }

    /**
     * The topic to subscribe to, e.g. `"post.{$args['id']}"`.
     *
     * Only events published to exactly this topic are considered.
     *
     * @param array<string,mixed> $args
     */
    public function topic(array $args, mixed $context): string
    {
        return '';
    }

    /**
     * Whether the event should be delivered to the subscriber.
     *
     * @param array<string,mixed> $args
     */
    public function filter(mixed $payload, array $args, mixed $context): bool
    {
        return true;
    }

    protected function originalResolver(): Closure
    {
        $resolver = parent::originalResolver() ?? function (mixed $root, array $args, mixed $context, ResolveInfo $info): mixed {
            $this->authorizeAndValidate([$root, $args, $context, $info]);

            return $root;
        };

        return function (mixed $root, array $args, mixed $context, ResolveInfo $info) use ($resolver): mixed {
            if ($root instanceof SubscriptionOperation) {
                $this->authorizeAndValidate([null, $args, $context, $info]);
                $args = $this->getArgs([null, $args, $context, $info]);
                $root->accept(SubscriptionManager::topic(static::class, $this->topic($args, $context)), $context);

                throw new SubscriptionAccepted;
            }

            if (!$root instanceof SubscriptionEvent) {
                return $resolver($root, $args, $context, $info);
            }

            try {
                // The arguments have already been validated when subscribing
                if (!$this->filter($root->payload, $this->getArgs([$root->payload, $args, $context, $info]), $context)) {
                    $root->skipped = true;

                    return null;
                }

                return $resolver($root->payload, $args, $context, $info);
            } catch (AuthorizationError $error) {
                $root->revoked = true;

                throw $error;
            }
        };
    }

    /**
     * @return array<string,mixed>
     */
    public function getAttributes(): array
    {
        // Allows to find the way back from the schema to this class
        return parent::getAttributes() + ['subscription' => $this];
    }
}
