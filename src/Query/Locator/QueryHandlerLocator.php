<?php

declare(strict_types=1);

namespace Componenta\CQRS\Query\Locator;

use Componenta\CQRS\Query\Exception\HandlerNotFoundException;
use Componenta\CQRS\Query\Exception\InvalidHandlerException;
use Componenta\CQRS\Query\Resolver\QueryNameResolution;
use Componenta\CQRS\Query\Resolver\QueryNameResolverInterface;
use Psr\Container\ContainerInterface;
use Componenta\CQRS\Internal\RegistrationNormalizer;
use Componenta\Reflection\CallableInspector;

/**
 * @phpstan-import-type Handler from RegistrationNormalizer
 * @phpstan-import-type Listener from RegistrationNormalizer
 */
final class QueryHandlerLocator implements QueryHandlerLocatorInterface, QuerySupportAwareInterface
{
    use QueryNameResolution;

    /** @var array<array-key, Handler> */
    private readonly array $handlers;

    /** @param array<array-key, mixed> $handlers */
    public function __construct(
        array $handlers,
        private readonly ContainerInterface $container,
        ?QueryNameResolverInterface $resolver = null,
    ) {
        $this->handlers = RegistrationNormalizer::handlers($handlers, 'query_handlers');
        $this->resolver = $resolver;
    }

    public function locateFor(object $query): callable
    {
        $queryName = $this->resolveQueryName($query);
        $descriptor = ($this->handlers[$queryName] ?? null);

        if ($descriptor === null) {
            throw new HandlerNotFoundException($query, queryName: $queryName);
        }

        $handler = $this->container->get($descriptor['service']);

        if ($descriptor['method'] === '__invoke') {
            $callable = CallableInspector::tryInspect($handler, deferAbstractDispatch: false);
            if ($callable === null) {
                throw InvalidHandlerException::serviceNotInvokable(
                    $descriptor['service'],
                    $queryName,
                );
            }

            return $callable;
        }

        $callable = CallableInspector::tryInspect([$handler, $descriptor['method']], deferAbstractDispatch: false);

        if ($callable === null) {
            throw InvalidHandlerException::serviceMethodNotCallable(
                $descriptor['service'],
                $descriptor['method'],
            );
        }

        return $callable;
    }

    public function supports(object $query): bool
    {
        return isset($this->handlers[
            $this->resolveQueryName($query)
        ]);
    }
}
