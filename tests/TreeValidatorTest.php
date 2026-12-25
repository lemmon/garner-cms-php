<?php

declare(strict_types=1);

namespace Garner\Tests;

use Garner\Content\TreeValidator;
use Garner\Content\ValidationIssue;
use PHPUnit\Framework\TestCase;

final class TreeValidatorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/garner-validate-' . bin2hex(random_bytes(6));
        $this->writeEntry('', []);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testAssetSidecarLayoutDoesNotReportContentCollision(): void
    {
        $this->writeEntry('about', ['title' => 'About']);
        $this->writeFile('about/photo.jpg', 'JPEGDATA');
        $this->writeFile('about/photo.jpg.json', '{"alt":"A cat"}');
        $this->writeFile('about/photo.jpg.md', 'A caption');

        // The loader ignores the sidecar, so validation must not flag a phantom
        // collision on "photo.jpg" for a layout that renders cleanly.
        self::assertSame([], $this->collisions());
    }

    public function testGenuineContentCollisionIsStillReported(): void
    {
        $this->writeEntry('about', ['title' => 'About']);
        $this->writeFile('about/data.json', '{"k":1}');
        $this->writeFile('about/data.yaml', 'k: 2');

        // Two real content files keyed "data" still collide.
        self::assertNotEmpty($this->collisions());
    }

    public function testATemplateNameInTheWrongCaseIsReported(): void
    {
        $this->writeFile('templates/article.twig', '');
        $this->writeFile('routes/+page.json', '{}');
        $this->writeFile('routes/right/+page.json', '{"template":"article"}');
        $this->writeFile('routes/wrong/+page.json', '{"template":"Article"}');
        // Without a file in any case, the default template is used by design.
        $this->writeFile('routes/none/+page.json', '{"template":"other"}');
        // A co-located template wins over the field.
        $this->writeFile('routes/own/+page.json', '{"template":"Article"}');
        $this->writeFile('routes/own/+template.twig', '');

        $issues = new TreeValidator(
            $this->root . '/routes',
            $this->root . '/templates',
        )->validate();

        self::assertCount(1, $issues);
        self::assertSame('wrong/+page.json', $issues[0]->path);
        self::assertSame(
            'Template "Article" doesn\'t match the case of its file "article.twig"',
            $issues[0]->message,
        );
    }

    public function testATemplateNameInTheWrongCaseForItsControllerIsReported(): void
    {
        $this->writeFile('controllers/article.php', '<?php return static fn(): array => [];');
        $this->writeFile('routes/+page.json', '{}');
        $this->writeFile('routes/right/+page.json', '{"template":"article"}');
        // The field still picks the controller beside a co-located template.
        $this->writeFile('routes/wrong/+page.json', '{"template":"Article"}');
        $this->writeFile('routes/wrong/+template.twig', '');
        $this->writeFile('routes/own/+page.json', '{"template":"Article"}');
        $this->writeFile('routes/own/+controller.php', '<?php return static fn(): array => [];');

        $issues = new TreeValidator(
            $this->root . '/routes',
            $this->root . '/templates',
            $this->root . '/controllers',
        )->validate();

        self::assertCount(1, $issues);
        self::assertSame('wrong/+page.json', $issues[0]->path);
        self::assertStringContainsString('"article.php"', $issues[0]->message);
    }

    public function testGarnersOwnFilesInTheWrongCaseAreReported(): void
    {
        $this->writeFile('+Site.json', '{}');
        $this->writeFile('about/+Page.json', '{}');
        $this->writeFile('blog/+page.json', '{}');
        $this->writeFile('blog/+Action.php', '');
        $this->writeFile('blog/+Controller.php', '');
        $this->writeFile('blog/+Template.twig', '');
        // Names Garner doesn't read here.
        $this->writeFile('blog/+Notes.md', '');
        $this->writeFile('blog/+Site.json', '{}');
        $this->writeFile('blog/Page.json', '{}');

        $messages = [];

        foreach (new TreeValidator($this->root)->validate() as $issue) {
            $messages[$issue->path] = $issue->message;
        }

        ksort($messages);

        self::assertSame(
            [
                '+Site.json',
                'about/+Page.json',
                'blog/+Action.php',
                'blog/+Controller.php',
                'blog/+Template.twig',
            ],
            array_keys($messages),
        );
        self::assertStringContainsString('"+page.json"', $messages['about/+Page.json']);
    }

    public function testEndpointSharesTheGlobalIdNamespace(): void
    {
        // A page id that collides with an endpoint's directory name is a duplicate,
        // reported here just as ContentIndex rejects it at build time.
        $this->writeEntry('duplicate', ['id' => 'feed.xml']);
        $this->writeFile('feed.xml/+controller.php', "<?php\nreturn static fn() => null;\n");

        $messages = implode("\n", array_map(
            static fn(ValidationIssue $issue): string => $issue->message,
            new TreeValidator($this->root)->validate(),
        ));

        self::assertStringContainsString('Duplicate page id "feed.xml"', $messages);
    }

    public function testActionOnlyEndpointSharesTheGlobalIdNamespace(): void
    {
        // Same bookkeeping as the controller-only endpoint case above, but for
        // a directory routable only through its +action.php.
        $this->writeEntry('duplicate', ['id' => 'subscribe']);
        $this->writeFile('subscribe/+action.php', "<?php\nreturn static fn() => null;\n");

        $messages = implode("\n", array_map(
            static fn(ValidationIssue $issue): string => $issue->message,
            new TreeValidator($this->root)->validate(),
        ));

        self::assertStringContainsString('Duplicate page id "subscribe"', $messages);
    }

    public function testRootHomeFallbackSharesTheGlobalIdNamespace(): void
    {
        // The root (no explicit id) falls back to "home", so a /home page
        // without its own id collides with it.
        $this->writeEntry('home', ['title' => 'Home']);

        $messages = implode("\n", array_map(
            static fn(ValidationIssue $issue): string => $issue->message,
            new TreeValidator($this->root)->validate(),
        ));

        self::assertStringContainsString('Duplicate page id "home"', $messages);
    }

    /**
     * @return list<string>
     */
    private function collisions(): array
    {
        $messages = array_map(
            static fn(ValidationIssue $issue): string => $issue->message,
            new TreeValidator($this->root)->validate(),
        );

        return array_values(array_filter($messages, static fn(
            string $message,
        ): bool => str_contains($message, 'collision')));
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function writeEntry(string $route, array $meta): void
    {
        $directory = $route === '' ? '' : $route . '/';
        $json = json_encode($meta, JSON_PRETTY_PRINT);
        $this->writeFile($directory . '+page.json', $json !== false ? $json : '{}');
    }

    private function writeFile(string $relativePath, string $contents): void
    {
        $path = $this->root . '/' . $relativePath;
        $directory = dirname($path);

        if (!is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }

        file_put_contents($path, $contents);
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $items = scandir($directory);

        foreach ($items === false ? [] : $items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $directory . '/' . $item;
            is_dir($path) && !is_link($path) ? $this->removeDirectory($path) : unlink($path);
        }

        rmdir($directory);
    }
}
