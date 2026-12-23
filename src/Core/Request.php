<?php

declare(strict_types=1);

namespace Garner\Core;

use JsonException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile as HttpFoundationUploadedFile;
use Symfony\Component\HttpFoundation\Request as HttpFoundationRequest;

/**
 * The current HTTP request. A thin, instance-based facade over HttpFoundation:
 * Garner code and userland see only this surface, never the wrapped request,
 * so the public API stays small and bare-accessor styled. One instance serves
 * the whole request; obtain it from Application::request().
 */
final class Request
{
    /**
     * @var array<string, UploadedFile|null>
     */
    private array $uploadedFiles = [];

    private function __construct(
        private readonly HttpFoundationRequest $inner,
    ) {}

    public static function fromGlobals(): self
    {
        return new self(HttpFoundationRequest::createFromGlobals());
    }

    /**
     * Build a request from a URI, primarily for tests and custom boot paths.
     * Scheme, host, port, path, and query are taken from the URI; `$server`
     * entries (e.g. HTTP_X_FORWARDED_PROTO) override the derived defaults.
     * $parameters become form fields for POST-style requests, and $body is the
     * raw request body (e.g. a JSON payload).
     *
     * @param array<string, mixed> $server
     * @param array<array-key, mixed> $parameters
     * @param array<string, mixed> $cookies
     * @param array<string, mixed> $files
     */
    public static function create(
        string $uri,
        string $method = 'GET',
        array $server = [],
        array $parameters = [],
        array $cookies = [],
        array $files = [],
        ?string $body = null,
    ): self {
        return new self(HttpFoundationRequest::create(
            uri: $uri,
            method: $method,
            parameters: $parameters,
            cookies: $cookies,
            files: $files,
            server: $server,
            content: $body,
        ));
    }

    /**
     * Apply this request to a file response Garner serves itself (see
     * StaticAssets::respond()): a conditional request (If-None-Match,
     * If-Modified-Since) gets a 304, HEAD gets no body, and Range gets a
     * partial response (or a 416 past the end). The one place the wrapped request meets a response.
     *
     * @internal
     */
    public function prepareFileResponse(BinaryFileResponse $response): BinaryFileResponse
    {
        // isNotModified() first: prepare() then sends a 304 without a body.
        $response->isNotModified($this->inner);
        $response->prepare($this->inner);

        // A range past the end gets a bodyless 416, but prepare() leaves the
        // whole file's Content-Length, so a client would wait for bytes that
        // never come, and the file's own caching, which mustn't apply to an
        // error about one request's range.
        if ($response->getStatusCode() === 416) {
            $response->headers->set('Content-Length', '0');
            $response->headers->set('Cache-Control', 'no-store');
        }

        return $response;
    }

    /**
     * The HTTP method, uppercased.
     */
    public function method(): string
    {
        return $this->inner->getMethod();
    }

    /**
     * A copy of this request that reads as a true GET: same URL, query,
     * headers, and cookies, but with the submitted payload dropped — no form
     * fields, no uploaded files, an empty body, and no Content-Type/Length.
     * The action-failure re-render presents it to read-side controllers, so
     * the re-render behaves exactly like the page's GET render: a controller
     * that branches on the method — or builds context from form(), json(),
     * body(), or file() — contributes its normal render context instead of
     * reacting to the (already handled) POST submission.
     */
    public function asGet(): self
    {
        $server = $this->inner->server->all();
        unset($server['CONTENT_TYPE'], $server['CONTENT_LENGTH']);
        unset($server['HTTP_CONTENT_TYPE'], $server['HTTP_CONTENT_LENGTH']);
        $server['REQUEST_METHOD'] = 'GET';

        // Rebuilt from scratch (bags shared with the original must not be
        // mutated), with the empty-string body deliberate: a null content
        // would make getContent() lazily read php://input — the original
        // POST body — on first use.
        return new self(new HttpFoundationRequest(
            query: $this->inner->query->all(),
            cookies: $this->inner->cookies->all(),
            server: $server,
            content: '',
        ));
    }

    /**
     * The route path of the request: no query string, and with any front-controller
     * base path stripped, so a subdirectory install still yields "/about".
     */
    public function path(): string
    {
        return $this->inner->getPathInfo();
    }

    /**
     * The base path stripped from path(), without a trailing slash: "" at web
     * root, "/blog" for a subdirectory install, "/blog/index.php" when the front
     * controller is addressed directly. Framework-built redirects re-attach it
     * so they stay inside the app.
     */
    public function basePath(): string
    {
        return $this->inner->getBaseUrl();
    }

    /**
     * The raw query string without the leading "?", verbatim as sent — canonical
     * redirects re-attach it, so it must not be re-encoded or re-ordered. Empty
     * when the request has none.
     */
    public function queryString(): string
    {
        $uri = $this->inner->getRequestUri();
        $pos = strpos($uri, '?');

        return $pos === false ? '' : substr($uri, $pos + 1);
    }

    /**
     * All query parameters, parsed the way PHP parses them — nested names
     * like `filter[a]` arrive as arrays. The whole-payload counterpart to
     * queryParam(), shaped to feed a schema validator in one call; values
     * are client input, so validate rather than assume scalars.
     *
     * @return array<string, mixed>
     */
    public function queryParams(): array
    {
        return $this->inner->query->all();
    }

    /**
     * The named query parameter's value, or the default when absent. A
     * parameter sent in a non-scalar shape (e.g. `name[]=x`) also reads as
     * absent — query strings are client input, same policy as cookie().
     * Complements queryString(), which stays the raw string so canonical
     * redirects can re-attach it verbatim.
     */
    public function queryParam(string $name, ?string $default = null): ?string
    {
        $value = $this->queryParams()[$name] ?? null;

        return is_scalar($value) ? (string) $value : $default;
    }

    /**
     * The named request header's value, or the default when the request
     * doesn't carry it. Header names are case-insensitive.
     */
    public function header(string $name, ?string $default = null): ?string
    {
        return $this->inner->headers->get($name, $default);
    }

    /**
     * The named request cookie's value, or the default when absent. A cookie
     * a client sends in a non-scalar shape (e.g. `name[]=x`) also reads as
     * absent: cookies are client input, and a malformed one should behave
     * like the tampered values it usually is — not throw (HttpFoundation's
     * InputBag::get() would raise BadRequestException on it).
     */
    public function cookie(string $name, ?string $default = null): ?string
    {
        $value = $this->inner->cookies->all()[$name] ?? null;

        return is_scalar($value) ? (string) $value : $default;
    }

    /**
     * The raw request body, unparsed.
     */
    public function body(): string
    {
        return $this->inner->getContent();
    }

    /**
     * Form fields from a submitted body (urlencoded or multipart), as PHP
     * parsed them — nested field names like `items[]` arrive as arrays.
     *
     * @return array<string, mixed>
     */
    public function form(): array
    {
        return $this->inner->request->all();
    }

    /**
     * The request body decoded as JSON. An empty body yields an empty array,
     * as does a payload that is valid JSON but not an object or list.
     *
     * @return array<array-key, mixed>
     * @throws JsonException on a malformed body
     */
    public function json(): array
    {
        $body = $this->body();

        if ($body === '') {
            return [];
        }

        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * The named uploaded file from a multipart submission, or null when the
     * field is absent (or holds multiple files — take those from form-level
     * handling when the need arises). Repeat calls return the same instance,
     * so the captured metadata stays valid after moveTo() consumes the upload.
     */
    public function file(string $name): ?UploadedFile
    {
        if (array_key_exists($name, $this->uploadedFiles)) {
            return $this->uploadedFiles[$name];
        }

        $file = $this->inner->files->get($name);

        return $this->uploadedFiles[$name] = $file instanceof HttpFoundationUploadedFile
            ? new UploadedFile($file)
            : null;
    }

    /**
     * Whether the request was made by htmx (it sends `HX-Request: true` on
     * every request it issues).
     */
    public function isHtmx(): bool
    {
        return $this->inner->headers->get('HX-Request') === 'true';
    }

    /**
     * Detect if the request arrived over HTTPS, honoring the X-Forwarded-Proto
     * header set by reverse proxies alongside the direct server variables.
     */
    public function isHttps(): bool
    {
        $forwarded = (string) $this->inner->headers->get('X-Forwarded-Proto', '');

        if (strtolower($forwarded) === 'https') {
            return true;
        }

        return (
            $this->inner->isSecure()
            || $this->inner->server->getString('REQUEST_SCHEME') === 'https'
        );
    }

    /**
     * The request's origin (scheme://host[:port]), no trailing slash — the
     * standard web-platform sense of the word, deliberately without the
     * basePath() prefix. Falls back to http://localhost when no Host header
     * is available (e.g. CLI), where the origin should be pinned via the
     * app.url config.
     */
    public function origin(): string
    {
        $host = trim(
            (string) (
                $this->inner->headers->get('Host') ?? $this->inner->server->getString('SERVER_NAME')
            ),
        );

        if ($host === '') {
            $host = 'localhost';
        }

        return ($this->isHttps() ? 'https' : 'http') . '://' . $host;
    }
}
