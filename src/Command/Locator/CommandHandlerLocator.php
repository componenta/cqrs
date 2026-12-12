<?php

declare(strict_types=1);

namespace Componenta\CQRS\Command\Locator;

use Componenta\CQRS\Command\Exception\HandlerNotFoundException;
use Componenta\CQRS\Command\Exception\InvalidHandlerException;
use Componenta\CQRS\Command\Resolver\CommandNameResolverInterface;
use Componenta\CQRS\Internal\HandlerResolver;
use Componenta\CQRS\Internal\RegistrationNormalizer;
use Psr\Container\ContainerInterface;

/** @phpstan-import-type Handler from RegistrationNormalizer */
final class CommandHandlerLocator implements CommandHandlerLocatorInterface, CommandSupportAwareInterface
{
    use CommandNameResolution;

    /** @var array<array-key, Handler> */
    private readonly array $handlers;

    /** @param array<array-key, mixed> $handlers */
    public function __construct(
        array $handlers,
        private readonly ContainerInterface $container,
        ?CommandNameResolverInterface $resolver = null,
    ) {
        $this->handlers = RegistrationNormalizer::handlers($handlers, 'command_handlers');
        $this->resolver = $resolver;
    }

    /** @inheritDoc */
    public function locateFor(object $command): callable
    {
        $commandName = $this->resolveCommandName($command);
        $descriptor = $this->handlers[$commandName]
            ?? throw new HandlerNotFoundException($commandName);

        return HandlerResolver::resolve($this->container, $descriptor, $commandName, InvalidHandlerException::class);
    }

    public function supports(object $command): bool
    {
        return isset($this->handlers[
            $this->resolveCommandName($command)
        ]);
    }
}
