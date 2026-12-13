<?php

declare(strict_types=1);

namespace PhrameCms\Core\Logging;

use InvalidArgumentException;
use PhrameCms\Core\Contract\LogContextStoreInterface;

final class AmbientLogContextStore implements LogContextStoreInterface
{
    /** @var array<string, string|int|float|bool> */
    private array $context = [];

    public function all(): array
    {
        return $this->context;
    }

    public function set(string $key, string|int|float|bool|null $value): void
    {
        self::assertValidKey($key);

        if ($value === null) {
            unset($this->context[$key]);

            return;
        }

        $this->context[$key] = $value;
    }

    public function with(array $context, callable $callback): mixed
    {
        $previous = $this->context;

        try {
            foreach ($context as $key => $value) {
                $this->set($key, $value);
            }

            return $callback();
        } finally {
            $this->context = $previous;
        }
    }

    public function clear(): void
    {
        $this->context = [];
    }

    private static function assertValidKey(string $key): void
    {
        if (trim($key) === '') {
            throw new InvalidArgumentException('Ambient log context key must not be empty or whitespace-only.');
        }
    }
}
