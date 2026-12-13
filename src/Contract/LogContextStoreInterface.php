<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

use InvalidArgumentException;
use Throwable;

interface LogContextStoreInterface
{
    /**
     * Returns the active ambient log context as an associative map of scalar values.
     *
     * Standard keys:
     * - `correlation_id` (string)
     * - `transport` ('http' | 'mcp' | 'cli' | 'internal')
     * - `actor_id` (string)
     * - `actor_type` ('human' | 'agent' | 'system')
     * - `operation` (string)
     * - `http_method` (string)
     * - `http_path` (string)
     * - `route` (string)
     *
     * @return array<string, string|int|float|bool>
     */
    public function all(): array;

    /**
     * Sets or removes (when null) a single ambient context key in the current scope.
     *
     * @throws InvalidArgumentException If $key is empty or whitespace-only
     */
    public function set(string $key, string|int|float|bool|null $value): void;

    /**
     * Executes $callback with $context merged on top of the current scope,
     * restoring the exact previous scope in a `finally` block.
     *
     * @template T
     * @param array<string, string|int|float|bool|null> $context
     * @param callable(): T $callback
     * @return T
     *
     * @throws InvalidArgumentException If any context key is empty or whitespace-only
     * @throws Throwable If $callback throws
     */
    public function with(array $context, callable $callback): mixed;

    /**
     * Clears all ambient context keys (called at transport boundary cleanup).
     */
    public function clear(): void;
}
