<?php

declare(strict_types=1);

namespace Garner\Render;

use Garner\Support\ExactCase;
use Symfony\Component\Filesystem\Path;
use Twig\Error\LoaderError;
use Twig\Loader\FilesystemLoader;

/**
 * Twig's filesystem loader, matching template names by exact case on every
 * platform, so an {% extends %} or {% include %} that would fail on Linux
 * fails in development too.
 */
final class TemplateLoader extends FilesystemLoader
{
    /**
     * What each name resolved to, with the parent's answer it was checked
     * against.
     *
     * @var array<string, array{string, string}>
     */
    private array $exact = [];

    /**
     * The parent answers from its own cache, which also holds files found
     * under a wrong-case name.
     */
    public function exists(string $name): bool
    {
        return $this->findTemplate($name, false) !== null;
    }

    protected function findTemplate(string $name, bool $throw = true): ?string
    {
        $file = parent::findTemplate($name, $throw);

        if ($file === null) {
            return null;
        }

        if (array_key_exists($name, $this->exact) && $this->exact[$name][0] === $file) {
            return $this->exact[$name][1];
        }

        $namespace = self::MAIN_NAMESPACE;
        $path = str_replace('\\', '/', $name);

        if (str_starts_with($path, '@')) {
            [$namespace, $path] = explode('/', substr($path, 1), 2);
        }

        // Twig resolves dot segments in the name before it looks at the disk.
        // The slash keeps a leading "~" from being read as the home directory.
        $path = ltrim(Path::canonicalize('/' . $path), '/');
        $spelling = null;

        foreach ($this->getPaths($namespace) as $root) {
            if (ExactCase::isFile($root, $path)) {
                // Not always the parent's file: an earlier path may hold one
                // that differs by case.
                $found = realpath($root . '/' . $path);
                $found = $found === false ? $root . '/' . $path : $found;
                $this->exact[$name] = [$file, $found];

                return $found;
            }

            $spelling ??= ExactCase::spelling($root, $path);
        }

        if (!$throw) {
            return null;
        }

        throw new LoaderError(sprintf(
            'Unable to find template "%s": the file is named "%s", and names must match by case.',
            $name,
            $spelling ?? basename($file),
        ));
    }
}
