<?php

declare(strict_types=1);

namespace Garner\Testing;

use ErrorException;
use Garner\Core\Application;
use Garner\Core\Request;
use Garner\Core\Router;
use Garner\Core\Session;
use Garner\Render\RenderedResponse;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * One visitor's requests to a site, run in process: no server, no browser.
 * Each request gets its own Application and goes through everything a live one
 * does (origin check, custom routes, pages, actions, media), and cookies carry
 * over to the next, so sessions and flash messages behave as they do live.
 * Use a second instance for a second visitor.
 *
 * Two differences from a live site. Redirects are returned, not followed:
 * assert on them, then get() their location(). An exception the site doesn't
 * catch, PHP warnings included, reaches the test instead of becoming an error page.
 */
final class BrowserSession
{
    /**
     * @var array<string, string>
     */
    private array $cookies = [];

    /**
     * @param string $origin Scheme and host for paths requested without one.
     */
    public function __construct(
        private readonly AppFactory $apps,
        private readonly string $origin = 'http://localhost',
    ) {}

    /**
     * @param string $uri A path with an optional query, or an absolute URL.
     * @param array<string, string> $headers
     */
    public function get(string $uri, array $headers = []): RenderedResponse
    {
        return $this->request('GET', $uri, headers: $headers);
    }

    /**
     * Submit a form.
     *
     * @param array<string, mixed> $form
     * @param array<string, string> $files Field name => path of a file to upload.
     * @param array<string, string> $headers
     */
    public function post(
        string $uri,
        array $form = [],
        array $files = [],
        array $headers = [],
    ): RenderedResponse {
        return $this->request('POST', $uri, $form, $files, $headers);
    }

    /**
     * Any other request, such as a JSON body or another method. A POST is sent
     * as one from the site's own pages; pass an `Origin` header to act as
     * another site.
     *
     * @param array<string, mixed> $form
     * @param array<string, string> $files Field name => path of a file to upload.
     * @param array<string, string> $headers
     */
    public function request(
        string $method,
        string $uri,
        array $form = [],
        array $files = [],
        array $headers = [],
        ?string $body = null,
    ): RenderedResponse {
        $url = preg_match('~^https?://~i', $uri) === 1
            ? $uri
            : rtrim($this->origin, '/') . '/' . ltrim($uri, '/');
        $server = [];

        if ($files !== []) {
            $server['CONTENT_TYPE'] = 'multipart/form-data';
        }

        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            $server[$key === 'CONTENT_TYPE' ? $key : 'HTTP_' . $key] = $value;
        }

        if (strtoupper($method) === 'POST') {
            $server['HTTP_ORIGIN'] ??= Request::create($url, server: $server)->origin();
        }

        // As a browser sends them: every value a string, nulls left out.
        $encoded = http_build_query($form);
        parse_str($encoded, $fields);

        // PHP leaves the raw body empty for multipart, so only without files.
        if ($form !== [] && $files === []) {
            $body ??= $encoded;
        }

        $uploads = array_map($this->upload(...), $files);
        $app = $this->apps->create(Request::create(
            uri: $url,
            method: $method,
            server: $server,
            parameters: $fields,
            cookies: $this->cookies,
            files: $uploads,
            body: $body,
        ));

        try {
            $response = $this->respond($app);
        } finally {
            // An Application is part of a reference cycle, so its SQLite files
            // stay open until PHP collects it; a long suite would run out.
            unset($app);
            gc_collect_cycles();

            // The copies the site didn't move away.
            foreach ($uploads as $upload) {
                new Filesystem()->remove($upload->getPathname());
            }
        }

        if (!$response instanceof RenderedResponse) {
            return $this->rendered($response);
        }

        $this->remember($response);

        return $response;
    }

    /**
     * The visitor's session as the next request would find it, for reading
     * what the site stored, such as a one-time code. Changes made to it are
     * not saved.
     */
    public function session(): Session
    {
        return $this->apps
            ->create(Request::create($this->origin, cookies: $this->cookies))
            ->session();
    }

    /**
     * Answer with PHP warnings and notices thrown, as ErrorHandler::register()
     * does live, so a page that would answer 500 can't pass a test. Deprecations
     * throw only in debug mode, as there; otherwise the test framework's own
     * handler gets them.
     */
    private function respond(Application $app): RenderedResponse|Response
    {
        $throwing = $app->isDebug() ? E_ALL : E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED;
        $previous = null;
        $previous = set_error_handler(static function (
            int $severity,
            string $message,
            string $file = '',
            int $line = 0,
        ) use ($throwing, &$previous): bool {
            if ((error_reporting() & $severity & $throwing) !== 0) {
                throw new ErrorException($message, 0, $severity, $file, $line);
            }

            return is_callable($previous) && $previous($severity, $message, $file, $line) !== false;
        });

        // As ErrorHandler::register() sets it. PHPUnit lowers the level while its
        // own handler is active, which would make every warning look silenced
        // with @; E_ALL would print deprecations into the page.
        $level = error_reporting($throwing);

        try {
            return new Router($app)->respond();
        } finally {
            error_reporting($level);
            restore_error_handler();
        }
    }

    private function remember(RenderedResponse $response): void
    {
        foreach ($response->cookies() as $line) {
            $cookie = Cookie::fromString($line, decode: true);

            if ($cookie->isCleared()) {
                unset($this->cookies[$cookie->getName()]);
                continue;
            }

            $this->cookies[$cookie->getName()] = (string) $cookie->getValue();
        }
    }

    /**
     * An upload of a copy of $path: the site moves an accepted upload away,
     * which must not take the test's fixture with it.
     */
    private function upload(string $path): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'garner-upload-');

        if ($copy === false) {
            throw new RuntimeException('Unable to create a temporary upload file');
        }

        new Filesystem()->copy($path, $copy, overwriteNewerFiles: true);

        $type = mime_content_type($path);

        return new UploadedFile($copy, basename($path), $type === false ? null : $type, test: true);
    }

    /**
     * A file Garner serves itself (a versioned asset, a media copy) in the
     * type every other response has.
     */
    private function rendered(Response $response): RenderedResponse
    {
        ob_start();
        $response->sendContent();
        $rendered = new RenderedResponse((string) ob_get_clean(), $response->getStatusCode());

        foreach ($response->headers->all() as $name => $values) {
            $rendered = $rendered->withHeader($name, implode(', ', $values));
        }

        return $rendered;
    }
}
