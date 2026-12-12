<?php

declare(strict_types=1);

namespace Componenta\CQRS\Internal;

use Componenta\CQRS\Command\Exception\InvalidHandlerException as InvalidCommandHandlerException;
use Componenta\CQRS\Query\Exception\InvalidHandlerException as InvalidQueryHandlerException;
use Componenta\Reflection\CallableInspector;
use Psr\Container\ContainerInterface;

/**
 * @internal
 * @phpstan-import-type Handler from RegistrationNormalizer
 */
final class HandlerResolver
{
    private function __construct() {}

    /**
     * The locator declares the native callable return type. Repeating it here
     * would make PHP validate the callable again and emit duplicate diagnostics.
     *
     * @param Handler $descriptor
     * @param class-string<InvalidCommandHandlerException|InvalidQueryHandlerException> $exceptionClass
     * @return callable
     */
    public static function resolve(
        ContainerInterface $container,
        array $descriptor,
        string $messageName,
        string $exceptionClass,
    ): mixed {
        $service = $descriptor['service'];
        $method = $descriptor['method'];
        $handler = $container->get($service);
        $invoke = $method === '__invoke';
        $callable = CallableInspector::tryInspect(
            $invoke ? $handler : [$handler, $method],
            deferAbstractDispatch: false,
        );

        if ($callable !== null) {
            return $callable;
        }

        throw $invoke
            ? $exceptionClass::serviceNotInvokable($service, $messageName)
            : $exceptionClass::serviceMethodNotCallable($service, $method);
    }
}
