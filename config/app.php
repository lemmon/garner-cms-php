<?php

declare(strict_types=1);

use Garner\Support\Env;
use Garner\Support\IdGeneratorType;

$debug = (static function (): bool {
    $configured = Env::get('APP_DEBUG');

    if ($configured !== null) {
        return filter_var($configured, FILTER_VALIDATE_BOOL);
    }

    return Env::isLocalhost();
})();

return [
    'name' => 'Garner',
    'environment' => Env::get('APP_ENV') ?? ($debug ? 'development' : 'production'),
    'debug' => $debug,
    // Site base URL (scheme://host, no trailing slash) exposed as `site.url`. When
    // null it is inferred from each request; pin it (or set APP_URL) for a canonical
    // origin in CLI builds, sitemaps, and absolute links.
    'url' => Env::get('APP_URL'),
    // Where each directory lives. Relative paths resolve against the project
    // root; an absolute path (starting with /) is used as-is, e.g. to keep
    // storage/ in a directory shared across releases.
    'paths' => [
        'app' => 'app',
        'routes' => 'routes',
        'runtime' => 'runtime',
        'storage' => 'storage',
        'public' => 'public',
    ],
    'server' => [
        // Port `garner serve` listens on. When it is taken, the next ones are
        // tried in order.
        'port' => 8000,
        // Fail when the port is taken instead. For projects where a moved port
        // breaks something: an APP_URL with a port in it, OAuth callbacks,
        // webhook tunnels, a frontend dev server proxying to a fixed address.
        'strict_port' => false,
    ],
    'csrf' => [
        // Reject cross-site form POSTs (mismatched Origin / Sec-Fetch-Site)
        // with a 403. Stateless — no sessions or tokens involved. Disable only
        // for sites that must accept form-encoded POSTs from other origins
        // (e.g. third-party webhook deliveries that send Origin headers).
        'check_origin' => true,
    ],
    'session' => [
        // Persistence for Session data. null uses the built-in FileSessionStore
        // (one file per session under `path`, PHP-serialized). Pass a
        // SessionStore instance, a class-string, or a callable returning one
        // for a custom backend (e.g. Redis) — same shape as `ids.generator`.
        'store' => null,
        // Where FileSessionStore keeps session files. null defaults to
        // storage/sessions. Relative paths resolve against the project root.
        'path' => null,
        'cookie' => 'garner_session',
        // Seconds a session (and its cookie) stays alive after its last write.
        'lifetime' => 7200,
    ],
    'store' => [
        // Where the durable key-value store keeps its SQLite file. null
        // defaults to storage/store.sqlite. Relative paths resolve against
        // the project root. Created lazily on first write.
        'path' => null,
    ],
    'cache' => [
        // Where the disposable application cache keeps its SQLite file. null
        // defaults to runtime/cache/data.sqlite. Relative paths resolve
        // against the project root. Created lazily on first write.
        'path' => null,
    ],
    'markdown' => [
        'allow_unsafe_links' => false,
        'html_input' => 'strip',
        // League CommonMark extensions added after Garner's defaults (core,
        // GitHub-flavored, attributes): a class name, an instance, or a
        // callable receiving the Environment (it may return an extension to
        // add). Entries naming a default are skipped. An extension's own
        // settings go alongside, under the key it documents, e.g.
        //   'extensions' => [League\CommonMark\Extension\Footnote\FootnoteExtension::class],
        //   'footnote' => ['backref_symbol' => '↑'],
        'extensions' => [],
    ],
    'media' => [
        // When resized and converted images are made. 'request': when the
        // browser first asks for one, so a page never waits on resizing (the
        // web server must hand misses under /media/ to Garner, as it does for
        // pages). 'render': while the page that names it renders, for hosts
        // where it can't.
        'generate' => 'request',
        // Encoder quality (1–100) for resized and converted images when a
        // template doesn't call quality(). PNG and GIF are lossless and have
        // none. Changing a value gives the affected images new URLs.
        'quality' => [
            'jpg' => 82,
            'webp' => 80,
            'avif' => 60,
        ],
    ],
    'ids' => [
        // Generator for scaffolded ids. Use an IdGeneratorType case for a built-in,
        // or an IdGenerator instance / callable / class-string for a custom one.
        // (Any unique string is a valid id regardless of generator.) Session ids
        // are unaffected — they always come from a dedicated CSPRNG generator.
        'generator' => IdGeneratorType::Cuid2,
    ],
    'rendering' => [
        'default_template' => 'default',
        'engine' => 'twig',
    ],
    'index' => [
        // Derived SQLite route index freshness policy.
        // null inherits app.debug: "scan" for changes in development,
        // "locked" cached index in production. Override with "scan" or "locked".
        'mode' => null,
    ],
    'preview' => [
        // How long (seconds) a `garner page:preview --open` one-time token
        // stays valid before it's discarded unused. It's already single-use
        // and can only ever be redeemed on the machine that generated it
        // (the token lives in the local disposable cache, never
        // `+page.json`), so this is housekeeping, not a security boundary —
        // no reason to keep it tight.
        'open_ttl' => 1800,
        // Serve every draft page without a preview link, for browsing
        // unpublished work locally. Anyone who can reach the site can then read
        // its drafts, so keep it out of config and .env files that get
        // deployed, .env.development included: without APP_ENV, the request's
        // host decides whether that file is read. Use `garner serve
        // --preview-drafts` or .env.local.
        'drafts' => filter_var(Env::get('APP_PREVIEW_DRAFTS'), FILTER_VALIDATE_BOOL),
    ],
    'twig' => [
        'cache' => null,
        'debug' => null,
        'auto_reload' => null,
        'strict_variables' => false,
    ],
];
