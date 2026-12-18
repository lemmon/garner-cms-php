<?php

declare(strict_types=1);

namespace Garner\Content;

/**
 * Turns an image transform recipe into a file. GD is the one implementation
 * today; Imagick or libvips can come later behind the same seam without
 * changing the template API.
 *
 * @internal
 */
interface ImageEngine
{
    /**
     * Whether this engine can write the format (`jpg`, `png`, `webp`, `avif`,
     * `gif`) on this PHP build.
     */
    public function supports(string $format): bool;

    /**
     * Write the derivative the recipe describes to $target. The caller handles
     * where it goes (a temporary file renamed into place); this only encodes.
     */
    public function render(ImageTransform $transform, string $target): void;
}
