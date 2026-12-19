<?php

declare(strict_types=1);

namespace Garner\Tests;

use Closure;
use Garner\Content\ImageEngine;
use Garner\Content\ImageTransform;
use RuntimeException;

/**
 * Writes a marker instead of pixels, so publishing can be tested without GD.
 */
final class FakeImageEngine implements ImageEngine
{
    /**
     * @var list<string>
     */
    public array $formats = ['jpg', 'png', 'gif', 'webp', 'avif'];

    /**
     * @var list<string>
     */
    public array $rendered = [];

    public ?RuntimeException $failure = null;

    /**
     * Runs before rendering, e.g. to change the source mid-render.
     *
     * @var (Closure(): void)|null
     */
    public ?Closure $beforeRender = null;

    public function supports(string $format): bool
    {
        return in_array($format, $this->formats, true);
    }

    public function render(ImageTransform $transform, string $target): void
    {
        if ($this->beforeRender !== null) {
            ($this->beforeRender)();
        }

        file_put_contents($target, 'partial');

        if ($this->failure !== null) {
            throw $this->failure;
        }

        $this->rendered[] = $transform->filename();
        file_put_contents($target, $transform->filename());
    }
}
