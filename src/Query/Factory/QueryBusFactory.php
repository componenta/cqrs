<?php

declare(strict_types=1);

namespace Componenta\CQRS\Query\Factory;

use Componenta\Config\ContainerValue;
use Componenta\CQRS\ConfigKey;
use Componenta\CQRS\Query\HandleQuery;
use Componenta\CQRS\Query\Middleware\MiddlewareInterface;
use Componenta\CQRS\Query\QueryBus;
use Componenta\CQRS\Exception\InvalidConfigurationException;

final class QueryBusFactory
{
    public function __invoke(ContainerValue $container): QueryBus
    {
        $handler = $container->service(HandleQuery::class);
        $middlewareIds = $container->config->get(ConfigKey::QUERY_MIDDLEWARES, []);

        if (!is_array($middlewareIds) || !array_is_list($middlewareIds)) {
            throw new InvalidConfigurationException(sprintf(
                'Configuration entry "%s" must be a list of middleware service ids.',
                ConfigKey::QUERY_MIDDLEWARES,
            ));
        }

        $middlewares = [];

        foreach ($middlewareIds as $index => $middlewareId) {
            if (!is_string($middlewareId) || trim($middlewareId) === '') {
                throw new InvalidConfigurationException(sprintf(
                    'Query middleware service id at index %d must be a non-empty string.',
                    $index,
                ));
            }

            $middlewares[] = $container->service($middlewareId, MiddlewareInterface::class);
        }

        return new QueryBus($handler, ...$middlewares);
    }
}
