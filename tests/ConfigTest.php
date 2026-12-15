<?php

declare(strict_types=1);

namespace Garner\Tests;

use Garner\Core\Application;
use Garner\Core\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class ConfigTest extends TestCase
{
    public function testTypedReadersReturnValuesOfTheirType(): void
    {
        $config = new Config([
            'mail' => [
                'dsn' => 'smtp://localhost',
                'port' => 25,
                'secure' => false,
                'headers' => ['X-Site' => 'demo'],
                'recipients' => ['a@example.com', 'b@example.com'],
            ],
        ]);

        self::assertSame('smtp://localhost', $config->string('mail.dsn'));
        self::assertSame(25, $config->int('mail.port'));
        self::assertFalse($config->bool('mail.secure'));
        self::assertSame(['X-Site' => 'demo'], $config->array('mail.headers'));
        self::assertSame(
            ['a@example.com', 'b@example.com'],
            $config->stringList('mail.recipients'),
        );
    }

    public function testMissingOrNullKeyFallsBackToTheDefault(): void
    {
        $config = new Config(['mail' => ['dsn' => null]]);

        self::assertSame('null://null', $config->string('mail.dsn', 'null://null'));
        self::assertSame(587, $config->int('mail.port', 587));
        self::assertTrue($config->bool('mail.secure', true));
        self::assertSame([], $config->array('mail.headers', []));
        self::assertSame([], $config->stringList('mail.recipients', []));
    }

    public function testMissingKeyWithoutADefaultFailsNamingTheKey(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Config "mail.dsn" is not set; expected a string.');

        new Config([])->string('mail.dsn');
    }

    public function testWrongTypeFailsNamingTheKeyAndTheType(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Config "app.session.lifetime" must be an int, got string.');

        new Config(['app' => ['session' => ['lifetime' => '3600']]])->int('app.session.lifetime');
    }

    public function testWrongTypeFailsEvenWithADefault(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Config "mail.dsn" must be a string, got array.');

        new Config(['mail' => ['dsn' => ['smtp']]])->string('mail.dsn', 'null://null');
    }

    public function testStringListRejectsANonStringItem(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage(
            'Config "notify.recipients" must be a list of strings; one item is int.',
        );

        new Config(['notify' => ['recipients' => ['a@example.com', 42]]])->stringList(
            'notify.recipients',
        );
    }

    public function testStringListReindexesAKeyedArray(): void
    {
        $config = new Config([
            'notify' => ['recipients' => ['sales' => 'a@example.com', 'ops' => 'b@example.com']],
        ]);

        self::assertSame(
            ['a@example.com', 'b@example.com'],
            $config->stringList('notify.recipients'),
        );
    }

    public function testApplicationConfigReadsByKeyOrReturnsTheReader(): void
    {
        $app = new Application(
            corePath: dirname(__DIR__),
            projectRootPath: dirname(__DIR__),
            config: ['mail' => ['dsn' => 'smtp://localhost']],
        );

        self::assertSame('smtp://localhost', $app->config('mail.dsn'));
        self::assertSame('fallback', $app->config('mail.missing', 'fallback'));
        self::assertSame('smtp://localhost', $app->config()->string('mail.dsn'));
        self::assertSame($app->config(), $app->config());
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function debugValues(): iterable
    {
        yield 'true' => [true, true];
        yield 'false' => [false, false];
        yield 'unset' => [null, false];
        yield 'env "true"' => ['true', true];
        yield 'env "1"' => ['1', true];
        yield 'env "false"' => ['false', false];
        yield 'env "0"' => ['0', false];
        yield 'env "off"' => ['off', false];
        yield 'env ""' => ['', false];
    }

    #[DataProvider('debugValues')]
    public function testIsDebugReadsEnvStringsAsBooleans(mixed $configured, bool $expected): void
    {
        $app = new Application(
            corePath: dirname(__DIR__),
            projectRootPath: dirname(__DIR__),
            config: ['app' => ['debug' => $configured]],
        );

        self::assertSame($expected, $app->isDebug());
    }
}
