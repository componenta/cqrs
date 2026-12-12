<?php

declare(strict_types=1);

namespace Componenta\CQRS\Command\Factory;

use Componenta\Config\ContainerValue;
use Componenta\CQRS\Command\Metadata\CommandMetadataProviderInterface;
use Componenta\CQRS\Command\Metadata\ReflectionCommandMetadataProvider;

final class CommandMetadataProviderFactory
{
    public function __invoke(ContainerValue $container): CommandMetadataProviderInterface
    {
        return new ReflectionCommandMetadataProvider();
    }
}
