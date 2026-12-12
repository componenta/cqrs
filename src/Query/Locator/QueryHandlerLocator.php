<?php

declare(strict_types=1);

namespace Componenta\CQRS\Query\Locator;

use Componenta\CQRS\Query\Exception\HandlerNotFoundException;
use Componenta\CQRS\Query\Exception\InvalidHandlerException;
use Componenta\CQRS\Query\Resolver\QueryNameResolution;
use Componenta\CQRS\Query\Resolver\QueryNameResolverInterface;
use Componenta\CQRS\Internal\HandlerResolver;
use Componenta\CQRS\Internal\RegistrationNormalizer;
use Psr\Container\ContainerInterface;

/** @phpstan-import-type Handler from RegistrationNormalizer */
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
        $descriptor = $this->handlers[$queryName]
            ?? throw new HandlerNotFoundException($query, queryName: $queryName);

        return HandlerResolver::resolve($this->container, $descriptor, $queryName, InvalidHandlerException::class);
    }

    public function supports(object $query): bool
    {
        return isset($this->handlers[
            $this->resolveQueryName($query)
        ]);
    }
}
