<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support\ExecutionMiddleware;

use Closure;
use GraphQL\Error\Error;
use GraphQL\Executor\ExecutionResult;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\AST\FragmentDefinitionNode;
use GraphQL\Language\AST\FragmentSpreadNode;
use GraphQL\Language\AST\InlineFragmentNode;
use GraphQL\Language\AST\SelectionSetNode;
use GraphQL\Language\Printer;
use GraphQL\Type\Schema;
use GraphQL\Utils\AST;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Rebing\GraphQL\Support\OperationParams;
use Rebing\GraphQL\Support\Subscription;
use Rebing\GraphQL\Support\Subscriptions\SubscriptionAccepted;
use Rebing\GraphQL\Support\Subscriptions\SubscriptionEvent;
use Rebing\GraphQL\Support\Subscriptions\SubscriptionManager;
use Rebing\GraphQL\Support\Subscriptions\SubscriptionOperation;

/**
 * Establishes a subscription instead of executing it right away.
 *
 * This middleware is always added via \Rebing\GraphQL\GraphQL::appendGraphqlExecutionMiddleware
 */
class SubscriptionExecutionMiddleware extends AbstractExecutionMiddleware
{
    public function __construct(
        private readonly SubscriptionManager $subscriptions,
        private readonly AuthFactory $auth,
    ) {
    }

    public function handle(string $schemaName, Schema $schema, OperationParams $params, $rootValue, $contextValue, Closure $next): ExecutionResult
    {
        if ($rootValue instanceof SubscriptionEvent || !$this->isSubscription($schema, $params)) {
            return $next($schemaName, $schema, $params, $rootValue, $contextValue);
        }

        // The default may have been changed by a middleware like `auth:sanctum`
        $guard = $this->subscriptions->guardForSchema($schemaName) ?? $this->auth->getDefaultDriver();
        $operation = new SubscriptionOperation(
            $schemaName,
            $params->query ?? Printer::doPrint($params->getParsedQuery()),
            $params->variables,
            $params->operation,
            $this->auth->guard($guard)->user(),
            $guard,
        );

        // Ends in the resolver of `Subscription`, i.e. after everything has been validated
        /** @var ExecutionResult $result */
        $result = $next($schemaName, $schema, $params, $operation, $contextValue);

        $errors = array_values(array_filter(
            $result->errors,
            static fn (Error $error): bool => !$error->getPrevious() instanceof SubscriptionAccepted,
        ));

        if ('' === $operation->topic || $errors) {
            // As per specs this is a "request error": there must be no `data`
            return new ExecutionResult(
                null,
                $errors ?: [new Error('The subscription could not be established')],
                $result->extensions ?? [],
            );
        }

        return $this->subscriptions->driverForSchema($schemaName)->subscribe($operation);
    }

    /**
     * Other fields of the `Subscription` type are executed like any other field.
     */
    private function isSubscription(Schema $schema, OperationParams $params): bool
    {
        $type = $schema->getSubscriptionType();

        if (null === $type) {
            return false;
        }

        $document = $params->getParsedQuery();
        $operation = AST::getOperationAST($document, $params->operation);

        if ('subscription' !== $operation?->operation) {
            return false;
        }

        $fragments = [];

        foreach ($document->definitions as $definition) {
            if ($definition instanceof FragmentDefinitionNode) {
                $fragments[$definition->name->value] = $definition->selectionSet;
            }
        }

        $name = $this->findField($operation->selectionSet, $fragments);

        return null !== $name && ($type->findField($name)?->config['subscription'] ?? null) instanceof Subscription;
    }

    /**
     * @param array<string,SelectionSetNode> $fragments Each one is visited at most once
     */
    private function findField(SelectionSetNode $selectionSet, array &$fragments): ?string
    {
        foreach ($selectionSet->selections as $selection) {
            $name = null;

            if ($selection instanceof FieldNode) {
                $name = $selection->name->value;
            } elseif ($selection instanceof InlineFragmentNode) {
                $name = $this->findField($selection->selectionSet, $fragments);
            } elseif ($selection instanceof FragmentSpreadNode && isset($fragments[$selection->name->value])) {
                $fragment = $fragments[$selection->name->value];
                unset($fragments[$selection->name->value]);
                $name = $this->findField($fragment, $fragments);
            }

            if (null !== $name) {
                return $name;
            }
        }

        return null;
    }
}
