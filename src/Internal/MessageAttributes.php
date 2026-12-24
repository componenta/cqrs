<?php

declare(strict_types=1);

namespace Componenta\CQRS\Internal;

use Componenta\CQRS\Exception\InvalidArgumentException;

/** @internal Shared by command operations, batch dispatch and query contexts. */
final class MessageAttributes
{
    /**
     * Copy by value to detach top-level PHP references while preserving nested state.
     *
     * @param array<array-key, mixed> $attributes
     * @return array<string, mixed>
     */
    public static function snapshot(array $attributes, string $invalidNameMessage): array
    {
        $snapshot = [];
        foreach ($attributes as $name => $value) {
            if (!is_string($name) || trim($name) === '') {
                throw new InvalidArgumentException($invalidNameMessage);
            }
            $snapshot[$name] = $value;
        }

        return $snapshot;
    }

    public static function assertName(string $name, string $owner): void
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException($owner . ' attribute name must be a non-empty string.');
        }

        if (!is_string(array_key_first([$name => true]))) {
            throw new InvalidArgumentException(sprintf(
                '%s attribute name "%s" is converted by PHP to an integer array key.',
                $owner,
                $name,
            ));
        }
    }
}
