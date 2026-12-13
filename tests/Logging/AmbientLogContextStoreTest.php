<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Logging;

use InvalidArgumentException;
use PhrameCms\Core\Logging\AmbientLogContextStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AmbientLogContextStoreTest extends TestCase
{
    public function testSetNullRemovalAndClear(): void
    {
        $store = new AmbientLogContextStore();

        self::assertSame([], $store->all());

        $store->set('correlation_id', 'corr-1');
        $store->set('attempt', 2);
        $store->set('duration_ms', 12.5);
        $store->set('dry_run', true);

        self::assertSame([
            'correlation_id' => 'corr-1',
            'attempt' => 2,
            'duration_ms' => 12.5,
            'dry_run' => true,
        ], $store->all());

        $store->set('attempt', null);
        self::assertSame([
            'correlation_id' => 'corr-1',
            'duration_ms' => 12.5,
            'dry_run' => true,
        ], $store->all());

        $store->clear();
        self::assertSame([], $store->all());
    }

    public function testWithMergesNestedScopesAndRestoresPreviousContext(): void
    {
        $store = new AmbientLogContextStore();
        $store->set('transport', 'http');
        $store->set('correlation_id', 'req-outer');

        $outerResult = $store->with(
            ['operation' => 'outer.op', 'actor_id' => 'user:1'],
            function () use ($store): string {
                self::assertSame([
                    'transport' => 'http',
                    'correlation_id' => 'req-outer',
                    'operation' => 'outer.op',
                    'actor_id' => 'user:1',
                ], $store->all());

                $store->set('route', 'api.entity.create');

                $innerResult = $store->with(
                    ['operation' => 'inner.op', 'actor_id' => null],
                    static function () use ($store): string {
                        self::assertSame([
                            'transport' => 'http',
                            'correlation_id' => 'req-outer',
                            'operation' => 'inner.op',
                            'route' => 'api.entity.create',
                        ], $store->all());

                        return 'inner-ok';
                    },
                );

                self::assertSame('inner-ok', $innerResult);
                self::assertSame([
                    'transport' => 'http',
                    'correlation_id' => 'req-outer',
                    'operation' => 'outer.op',
                    'actor_id' => 'user:1',
                    'route' => 'api.entity.create',
                ], $store->all());

                return 'outer-ok';
            },
        );

        self::assertSame('outer-ok', $outerResult);
        self::assertSame([
            'transport' => 'http',
            'correlation_id' => 'req-outer',
        ], $store->all());
    }

    public function testWithRestoresPreviousContextWhenCallbackThrows(): void
    {
        $store = new AmbientLogContextStore();
        $store->set('transport', 'mcp');

        $thrower = static function () use ($store): string {
            $store->set('extra', 'temp');

            if ($store->all() !== []) {
                throw new RuntimeException('boom');
            }

            return 'unreachable';
        };

        try {
            $store->with(
                ['correlation_id' => 'mcp-1', 'operation' => 'entity.create'],
                $thrower,
            );
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        self::assertSame(['transport' => 'mcp'], $store->all());
    }

    public function testWithRestoresPreviousContextWhenPartialInvalidKeyThrows(): void
    {
        $store = new AmbientLogContextStore();
        $store->set('transport', 'cli');

        try {
            $store->with(
                ['correlation_id' => 'cli-1', '   ' => 'bad'],
                static fn(): string => 'unreachable',
            );
            self::fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException) {
            // Expected
        }

        self::assertSame(['transport' => 'cli'], $store->all());
    }

    #[DataProvider('invalidKeyProvider')]
    public function testSetRejectsEmptyOrWhitespaceKey(string $key): void
    {
        $store = new AmbientLogContextStore();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Ambient log context key must not be empty or whitespace-only.');

        $store->set($key, 'value');
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function invalidKeyProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces' => ['   '];
        yield 'tabs and newline' => ["\t\n"];
    }
}
