<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support\Subscriptions;

use RuntimeException;

/**
 * Ends the execution once the subscription has been accepted, as there's no value yet.
 *
 * Removed from the result by `SubscriptionExecutionMiddleware`; never reaches the client.
 *
 * @internal
 */
final class SubscriptionAccepted extends RuntimeException
{
}
