<?php

declare(strict_types=1);

namespace Componenta\CQRS\Command\Factory;

use Componenta\Config\ContainerValue;
use Componenta\CQRS\Command\Locator\CommandHandlerLocator;
use Componenta\CQRS\Command\Locator\CommandHandlerLocatorInterface;
use Componenta\CQRS\Command\Resolver\CommandNameResolverInterface;
use Componenta\CQRS\ConfigKey;
use Componenta\CQRS\Exception\InvalidConfigurationException;

final class CommandHandlerLocatorFactory
{
    public function __invoke(ContainerValue $container): CommandHandlerLocatorInterface
    {
        $maps = $container->get(ConfigKey::MAPS);

        if (!is_array($maps) || !is_array($maps['command_handlers'] ?? null)) {
            throw new InvalidConfigurationException(sprintf(
                'Container entry "%s" must contain array "command_handlers".',
                ConfigKey::MAPS,
            ));
        }

        return new CommandHandlerLocator(
            $maps['command_handlers'],
            $container->container,
            $container->findService(CommandNameResolverInterface::class),
        );
    }
}
