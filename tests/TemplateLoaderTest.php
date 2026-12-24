<?php

declare(strict_types=1);

namespace Garner\Tests;

use Garner\Render\TemplateLoader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Twig\Error\LoaderError;

final class TemplateLoaderTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/garner-loader-' . bin2hex(random_bytes(6));
        new Filesystem()->dumpFile($this->root . '/one/home.twig', 'Home');
        new Filesystem()->dumpFile($this->root . '/one/Footer.twig', 'Wrong footer');
        new Filesystem()->dumpFile($this->root . '/two/footer.twig', 'Footer');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function testAWrongCaseNameStaysMissing(): void
    {
        $loader = new TemplateLoader($this->root . '/one');

        self::assertFalse($loader->exists('Home.twig'));
        self::assertFalse($loader->exists('Home.twig'));
        self::assertTrue($loader->exists('home.twig'));

        $this->expectException(LoaderError::class);
        $loader->getSourceContext('Home.twig');
    }

    public function testAnExactMatchInALaterPathWins(): void
    {
        $loader = new TemplateLoader([$this->root . '/one', $this->root . '/two']);

        self::assertSame('Footer', $loader->getSourceContext('footer.twig')->getCode());
    }

    public function testDotSegmentsResolveAsInTwig(): void
    {
        $loader = new TemplateLoader($this->root . '/one');

        self::assertTrue($loader->exists('partials/../home.twig'));
        self::assertTrue($loader->exists('./home.twig'));
    }

    public function testATildeIsPartOfTheName(): void
    {
        new Filesystem()->dumpFile($this->root . '/one/~nav.twig', 'Nav');

        self::assertTrue(new TemplateLoader($this->root . '/one')->exists('~nav.twig'));
    }
}
