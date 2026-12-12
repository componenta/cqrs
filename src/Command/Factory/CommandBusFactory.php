<?php

declare(strict_types=1);

namespace Componenta\CQRS\Command\Factory;

use Componenta\Config\ContainerValue;
use Componenta\CQRS\Command\CommandBus;
use Componenta\CQRS\Command\Middleware\HandleCommandHandler;
use Componenta\CQRS\Command\Middleware\MiddlewareInterface;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\OperationFactoryInterface;
use Componenta\CQRS\ConfigKey;
use Componenta\CQRS\Exception\InvalidConfigurationException;

final class CommandBusFactory
{
    public function __invoke(ContainerValue $container): CommandBus
    {
        $handler = $container->service(HandleCommandHandler::class, OperationHandlerInterface::class);
        $middlewareIds = $container->config->get(ConfigKey::COMMAND_MIDDLEWARES, []);

        if (!is_array($middlewareIds) || !array_is_list($middlewareIds)) {
            throw new InvalidConfigurationException(sprintf(
                'Configuration entry "%s" must be a list of middleware service ids.',
                ConfigKey::COMMAND_MIDDLEWARES,
            ));
        }

        $middlewares = [];

        foreach ($middlewareIds as $index => $middlewareId) {
            if (!is_string($middlewareId) || trim($middlewareId) === '') {
                throw new InvalidConfigurationException(sprintf(
                    'Command middleware service id at index %d must be a non-empty string.',
                    $index,
                ));
            }

            $middlewares[] = $container->service($middlewareId, MiddlewareInterface::class);
        }

        $operationFactory = $container->findService(OperationFactoryInterface::class)
            ?? (new OperationFactoryFactory())($container);

        return new CommandBus(
            commandHandler: $handler,
            middlewares: $middlewares,
            operationFactory: $operationFactory,
        );
    }
}
