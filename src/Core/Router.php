<?php

declare(strict_types=1);

namespace Garner\Core;

use Garner\Render\RenderedResponse;

final class Router
{
    public function __construct(
        private readonly Application $app,
    ) {}

    public function dispatch(): never
    {
        $request = $this->app->request();
        $path = $request->path();

        // Before any producer runs — custom routes, pages, and endpoints are
        // all form targets, so they share the same cross-site POST protection.
        if ($this->originCheckEnabled() && OriginCheck::rejects($request)) {
            $this->emit(RenderedResponse::text("Cross-site form submission rejected.\n", 403));
        }

        if ($path === '/favicon.ico') {
            $this->renderFavicon();
        }

        // Files the web server found no file for: a versioned URL from asset()
        // (serve the file it versions), or a copy in public/media/ that HTML
        // links but this disk lacks (a page cache served the HTML, a new
        // release, another server), made again from its record. Not page
        // responses: no session cookie.
        $file = $this->app->staticAssets()->respond(
            $path,
            $request,
        ) ?? $this->app->mediaEndpoint()->respond($path, $request);
        if ($file !== null) {
            // PHP appends default_charset to any text/* Content-Type it sends;
            // a static file's encoding is its own (see StaticAssets::TYPES).
            ini_set('default_charset', '');
            $file->send();
            exit();
        }

        $customResponse = $this->app->customRoutes()->respond(
            $path,
            $this->app,
            $request->queryString(),
            $request->basePath(),
        );
        if ($customResponse !== null) {
            $this->emit($customResponse);
        }

        $this->emit($this->app->publicSite()->respond(
            $path,
            $request->queryString(),
            $request->basePath(),
        ));
    }

    /**
     * Send a rendered response from any producer (custom routes, canonical-path
     * handling, and page/endpoint controllers alike). Redirects need no special
     * casing: the Location header rides the response verbatim — whoever built
     * the redirect owns its query. Session persistence and the session cookie
     * ride along via Application::attachSessionCookie() — shared with
     * ErrorHandler::emit(), so error responses honor session state too.
     */
    private function emit(RenderedResponse $response): never
    {
        $this->app->attachSessionCookie($response)->send();
        exit();
    }

    private function originCheckEnabled(): bool
    {
        return (bool) $this->app->config('app.csrf.check_origin', true);
    }

    private function renderFavicon(): never
    {
        $favicon = $this->app->favicon();

        $this->emit(new RenderedResponse(
            body: $favicon->content(),
            contentType: $favicon->contentType(),
        ));
    }
}
