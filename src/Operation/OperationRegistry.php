<?php

declare(strict_types=1);

namespace Phrame\Core\Operation;

use Phrame\Core\Contract\OperationInterface;
use Phrame\Core\Exception\CoreException;
use Phrame\Core\Exception\OperationNotFoundException;

final class OperationRegistry
{
    public const string OPERATION_TAG = 'phrame.operation';

    /** @var array<string, OperationInterface> */
    private array $operations = [];

    /**
     * @param iterable<OperationInterface> $operations
     */
    public function __construct(iterable $operations = [])
    {
        foreach ($operations as $operation) {
            $this->register($operation);
        }
    }

    /**
     * Registers an operation keyed by its metadata name.
     *
     * @throws CoreException If the operation name is empty or already registered
     */
    public function register(OperationInterface $operation): void
    {
        $name = $operation->metadata()->name;

        if (trim($name) === '') {
            throw new CoreException('Operation name must be a non-empty string.');
        }

        if (isset($this->operations[$name])) {
            throw new CoreException(sprintf('Duplicate operation name "%s".', $name));
        }

        $this->operations[$name] = $operation;
    }

    /**
     * @throws OperationNotFoundException If no operation is registered under the given name
     */
    public function get(string $name): OperationInterface
    {
        if (!isset($this->operations[$name])) {
            throw OperationNotFoundException::forOperation($name);
        }

        return $this->operations[$name];
    }

    public function has(string $name): bool
    {
        return isset($this->operations[$name]);
    }

    /**
     * @return array<string, OperationInterface>
     */
    public function all(): array
    {
        return $this->operations;
    }
}
