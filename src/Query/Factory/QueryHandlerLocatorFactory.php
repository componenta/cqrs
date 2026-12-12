<?php

declare(strict_types=1);

namespace Componenta\CQRS\Query\Factory;

use Componenta\Config\ContainerValue;
use Componenta\CQRS\ConfigKey;
use Componenta\CQRS\Query\Locator\QueryHandlerLocator;
use Componenta\CQRS\Query\Locator\QueryHandlerLocatorInterface;
use Componenta\CQRS\Query\Resolver\QueryNameResolverInterface;
use Componenta\CQRS\Exception\InvalidConfigurationException;

final class QueryHandlerLocatorFactory
{
    public function __invoke(ContainerValue $container): QueryHandlerLocatorInterface
    {
        $maps = $container->get(ConfigKey::MAPS);

        if (!is_array($maps) || !is_array($maps['query_handlers'] ?? null)) {
            throw new InvalidConfigurationException(sprintf(
                'Container entry "%s" must contain array "query_handlers".',
                ConfigKey::MAPS,
            ));
        }

        return new QueryHandlerLocator(
            $maps['query_handlers'],
            $container->container,
            $container->findService(QueryNameResolverInterface::class),
        );
    }
}
