<?php

declare(strict_types=1);

namespace Componenta\CQRS\Command;

use Componenta\CQRS\Clock\UtcClock;
use Componenta\CQRS\Command\Exception\OperationAlreadyCompletedException;
use DateTimeImmutable;
use Componenta\CQRS\Exception\InvalidArgumentException;
use Componenta\CQRS\Internal\MessageAttributes;
use Componenta\Identity\UuidFactory;
use Componenta\Identity\UuidInterface;

final class Operation implements OperationInterface
{
    /** @var array<string, mixed> */
    public private(set) readonly array $attributes;

    public bool $isCompleted { get => $this->result !== null; }

    /**
     * @param array<string, mixed> $attributes
     * @throws InvalidArgumentException If an attribute name is invalid.
     */
    public function __construct(
        public readonly UuidInterface $id,
        public readonly object $command,
        public readonly DateTimeImmutable $createdAt,
        array $attributes = [],
        public readonly ?OperationResult $result = null,
    ) {
        $this->attributes = MessageAttributes::snapshot($attributes, 'Operation attribute names must be non-empty strings.');
    }

    /**
     * Creates an operation from supplied values, defaulting to UUIDv7 and current UTC time.
     *
     * @param array<string, mixed> $attributes
     * @throws InvalidArgumentException If an attribute name is invalid.
     */
    public static function create(
        object $command,
        array $attributes = [],
        ?DateTimeImmutable $createdAt = null,
        ?UuidInterface $id = null,
    ): self {
        if ($id === null) {
            /** @var UuidFactory $defaultUuidFactory */
            static $defaultUuidFactory = new UuidFactory();
            $id = $defaultUuidFactory->generate();
        }

        return new self(
            id: $id,
            command: $command,
            createdAt: $createdAt ?? (new UtcClock())->now(),
            attributes: $attributes,
        );
    }

    public function withResult(OperationResult $result): OperationInterface
    {
        if ($this->isCompleted) {
            throw new OperationAlreadyCompletedException('Operation already has result');
        }

        return clone($this, ['result' => $result]);
    }

    public function withAttributes(array $attributes): OperationInterface
    {
        return new self(
            id: $this->id,
            command: $this->command,
            createdAt: $this->createdAt,
            attributes: $attributes,
            result: $this->result,
        );
    }

    public function withAttribute(string $name, mixed $value): OperationInterface
    {
        MessageAttributes::assertName($name, 'Operation');

        return new self(
            id: $this->id,
            command: $this->command,
            createdAt: $this->createdAt,
            attributes: [...$this->attributes, $name => $value],
            result: $this->result,
        );
    }

    public function withoutAttribute(string $name): OperationInterface
    {
        MessageAttributes::assertName($name, 'Operation');

        $attributes = $this->attributes;
        unset($attributes[$name]);

        return new self(
            id: $this->id,
            command: $this->command,
            createdAt: $this->createdAt,
            attributes: $attributes,
            result: $this->result,
        );
    }
}
