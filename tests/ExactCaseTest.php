<?php

declare(strict_types=1);

namespace Garner\Tests;

use Garner\Support\ExactCase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ExactCaseTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/garner-case-' . bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->root);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function testMatchesEverySegmentByCase(): void
    {
        new Filesystem()->dumpFile($this->root . '/Blog/hello.css', '');

        self::assertTrue(ExactCase::isFile($this->root, 'Blog/hello.css'));
        self::assertFalse(ExactCase::isFile($this->root, 'blog/hello.css'));
        self::assertFalse(ExactCase::isFile($this->root, 'Blog/Hello.css'));
        self::assertSame('Blog/hello.css', ExactCase::spelling($this->root, 'blog/Hello.css'));
        self::assertNull(ExactCase::spelling($this->root, 'blog/other.css'));
    }

    /**
     * Whatever the filesystem finds under another Unicode form of the name
     * counts as found: macOS does, Linux doesn't.
     */
    public function testAnotherUnicodeFormOfANameIsNotACaseMismatch(): void
    {
        new Filesystem()->dumpFile($this->root . "/cafe\u{301}.css", '');
        $composed = "caf\u{e9}.css";

        self::assertSame(
            is_file($this->root . '/' . $composed),
            ExactCase::isFile($this->root, $composed),
        );
    }
}
