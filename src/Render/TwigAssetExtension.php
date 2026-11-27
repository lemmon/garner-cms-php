<?php

declare(strict_types=1);

namespace Garner\Render;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Garner's `asset()` function: a versioned URL for a static file in
 * `public/`, for long-lived caching (see StaticAssets).
 *
 * An extension rather than `$twig->addFunction()`, so a site's own `asset`
 * function (from `app/twig.php`, added later) takes precedence instead of
 * failing as a duplicate.
 */
final class TwigAssetExtension extends AbstractExtension
{
    public function __construct(
        private readonly StaticAssets $assets,
    ) {}

    public function getFunctions(): array
    {
        return [
            new TwigFunction('asset', $this->assets->url(...)),
        ];
    }
}
