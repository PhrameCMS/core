<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Logging;

use InvalidArgumentException;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Logging\NullLoggerChannelFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class NullLoggerChannelFactoryTest extends TestCase
{
    public function testReturnsSharedNullLoggerForValidChannelNames(): void
    {
        $factory = new NullLoggerChannelFactory();

        $app = $factory->channel(LoggerChannelFactoryInterface::DEFAULT_CHANNEL);
        $core = $factory->channel('core');
        $minLength = $factory->channel('a');
        $maxLength = $factory->channel('a' . str_repeat('b', 63));
        $custom = $factory->channel('acme.shop_v2-beta');

        self::assertInstanceOf(NullLogger::class, $app);
        self::assertSame($app, $factory->channel('app'));
        self::assertSame($app, $core);
        self::assertSame($app, $minLength);
        self::assertSame($app, $maxLength);
        self::assertSame($app, $custom);
    }

    #[DataProvider('invalidChannelNameProvider')]
    public function testRejectsInvalidChannelNames(string $channel): void
    {
        $factory = new NullLoggerChannelFactory();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Invalid log channel name "%s"', $channel));

        $factory->channel($channel);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function invalidChannelNameProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => ['   '];
        yield 'uppercase' => ['App'];
        yield 'contains uppercase' => ['myChannel'];
        yield 'leading digit' => ['1channel'];
        yield 'leading dash' => ['-channel'];
        yield 'leading underscore' => ['_channel'];
        yield 'leading dot' => ['.channel'];
        yield 'contains slash' => ['acme/shop'];
        yield 'contains space' => ['my channel'];
        yield 'trailing newline' => ["app\n"];
        yield 'exceeds 64 chars' => ['a' . str_repeat('b', 64)];
    }
}
