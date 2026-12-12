<?php

declare(strict_types=1);

namespace Componenta\CQRS\Command\Factory;

use Componenta\Config\ContainerValue;
use Componenta\CQRS\Command\Locator\CommandListenersLocator;
use Componenta\CQRS\Command\Locator\CommandListenersLocatorInterface;
use Componenta\CQRS\Command\Resolver\CommandNameResolverInterface;
use Componenta\CQRS\ConfigKey;
use Componenta\CQRS\Exception\InvalidConfigurationException;

final class CommandListenerLocatorFactory
{
    public function __invoke(ContainerValue $container): CommandListenersLocatorInterface
    {
        $maps = $container->get(ConfigKey::MAPS);

        if (!is_array($maps) || !is_array($maps['command_listeners'] ?? null)) {
            throw new InvalidConfigurationException(sprintf(
                'Container entry "%s" must contain array "command_listeners".',
                ConfigKey::MAPS,
            ));
        }

        return new CommandListenersLocator(
            $maps['command_listeners'],
            $container->container,
            $container->findService(CommandNameResolverInterface::class),
        );
    }
}
