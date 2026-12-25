# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- **A test harness for sites, `Garner\Testing`.** `AppFactory` boots a site from
  its own routes, code and config, with `storage/` and `runtime/` in a temporary
  directory and `MAILER_DSN` set to `null://null`. `BrowserSession` sends it
  requests as one visitor, carrying cookies and sessions from one to the next,
  through the same steps as a live request. No server or browser, and no
  dependency on a test framework.
  ([#15](https://github.com/lemmon/garner-cms-php/issues/15))
- **`$app->config()->all()`** returns the whole merged configuration.
  ([#15](https://github.com/lemmon/garner-cms-php/issues/15))
- **`RenderedResponse::lines()`** sends plain text with one entry per line, for
  endpoints like `robots.txt` and `sitemap.txt`.
  ([#18](https://github.com/lemmon/garner-cms-php/issues/18))
- **`garner page:move <from> <to>`** moves a page and everything beneath it to a
  new route and rebuilds the index. It refuses a route that is already taken,
  lists every route that changes, and says when a page without its own `id` gets
  a new one from its directory name, or when a draft ancestor hides or reveals
  pages. Supports `--dry-run` and `--json`.
  ([#25](https://github.com/lemmon/garner-cms-php/issues/25))

### Changed

- **Names match by exact case on every platform,** as they do on Linux, so a
  wrong-case name fails in development and not after a deploy. Until now macOS
  and Windows found the file anyway. This covers the `template` field (for the
  template and its controller), Twig's `extends` and `include`, `asset()`,
  files served by `garner serve`, and the route given to `page:draft`,
  `page:publish` and `page:preview`. Those commands and `page:move` suggest the
  right spelling, and `page:create` refuses a route that would land in an
  existing directory of a different case. A site that works on Linux is
  unaffected.
- **`garner validate` reports a `template` whose case differs from its file's,**
  either the template's or the controller's. Such a page renders with the
  default template or without its controller's data.
- **`garner validate` reports Garner's own files named in the wrong case,** such
  as `+Page.json` or `+Controller.php`. macOS and Windows still find them, but
  Linux doesn't.

## [0.14.0] - 2026-12-20

### Changed

- **Resized images are made when the browser first asks for them,** not while
  the page renders, so an image-heavy page no longer waits on resizing. `url`,
  `srcset()` and `sources()` record the recipe and return the URL, and the
  media endpoint makes the copy on its first request. A copy that can't be
  made redirects to the original (a 500 in debug mode). Set
  `app.media.generate` to `render` for the previous behaviour, on a host where
  missing files under `/media/` can't reach Garner.
  ([#46](https://github.com/lemmon/garner-cms-php/issues/46))
- **lemmon/validator 0.20.** Garner's own use is unaffected, but 0.20 changes
  coercion, `pipe()` and default error messages. A site whose actions build
  their own schemas should check its
  [changelog](https://github.com/lemmon/validator-php/blob/main/CHANGELOG.md)
  before updating.

## [0.13.0] - 2026-12-19

### Added

- **`file.width()` and `file.height()`** read an image's size from the file
  itself, for `<img width height>`, instead of numbers typed into the sidecar
  that go stale when the image is replaced. They follow EXIF rotation the way
  browsers do (without needing ext-exif), read an SVG's `width`/`height` or
  `viewBox`, and return null for anything that isn't an image. `page:show`
  lists them for each file.
  ([#36](https://github.com/lemmon/garner-cms-php/issues/36))
- **`file.alt()`** returns the sidecar's `alt`, or null when none is set. An
  empty `alt` stays an empty string, marking a decorative image.
  ([#36](https://github.com/lemmon/garner-cms-php/issues/36))
- **Image transforms.** `file.resize(800)`, `crop(400, 400)`, `ratio(16, 9)`,
  `format('webp')` and `quality(75)` chain into a recipe whose `url` writes
  the derivative into `public/media/` the first time a template asks for it,
  using GD. `width` and `height` are known without generating anything.
  Images are never upscaled or distorted, EXIF orientation is applied, crops
  centre on a sidecar `"focus": [x, y]`, and metadata is stripped. Default
  qualities are configurable per format in `app.media.quality` (JPEG 82, WebP
  80, AVIF 60).
  ([#35](https://github.com/lemmon/garner-cms-php/issues/35))
- **`srcset(widths)` and `sources(widths, formats)`** on any image or recipe.
  `srcset` drops widths larger than the image; `sources` returns `type` and
  `srcset` per extra format for a `<picture>`, leaving out formats the host
  can't write. SVG and animated images pass through as the original.
  ([#35](https://github.com/lemmon/garner-cms-php/issues/35))
- **Missing media is made again on request.** Each copy published into
  `public/media/` is recorded in `storage/media.sqlite`, and a request for a
  missing one (HTML from a page cache or CDN, a new release, another server)
  is made from its record and served. Only recorded copies are made, so no
  arbitrary sizes. A changed source redirects to its current original once a
  render has published it. A file that moves keeps its URLs. nginx
  needs `try_files $uri /index.php$is_args$args;` in its `/media/` block.
  ([#31](https://github.com/lemmon/garner-cms-php/issues/31))
- **`garner media:clean`** removes copies whose source is gone or has
  changed, and temporary files left by a render that died. `--dry-run` lists
  them. A removed copy's record is kept for 30 days, for other servers and for
  redirects from cached HTML. Copies made before this release have no record and stay unless
  `--unrecorded` is passed, since they can't be made again; `--all` removes
  every copy and record.
  ([#32](https://github.com/lemmon/garner-cms-php/issues/32))

### Changed

- **A format the host can't write falls back** to WebP, then the source
  format, and is logged once. A derivative that can't be made (too little
  memory, pixel data GD can't decode, no GD) is logged and the original is
  served, or left out of a `srcset`; in debug mode it throws. An image whose
  size can't be read throws when a recipe starts from it. A request starts no
  new resizing after 10 seconds spent on it; later requests make the rest.
  `garner validate` lists the formats this PHP can write.
  ([#35](https://github.com/lemmon/garner-cms-php/issues/35))

## [0.12.0] - 2026-12-16

### Added

- **Typed config readers.** `$app->config()` with no key returns a `Config`
  with `string()`, `int()`, `bool()`, `array()` and `stringList()`, so app code
  reads `$app->config()->string('mail.dsn')` instead of casting. A wrong type,
  or a missing key with no default, throws naming the key instead of turning
  into `""` or `[]`. `$app->config(key, default)` is unchanged.
  ([#16](https://github.com/lemmon/garner-cms-php/issues/16))
- **`Pages::findById($id, drafts: true)`** resolves a draft page, or a page
  beneath a draft, by its id, matching `find()`, `children()` and `index()`.
  The default and `site.findById()` in templates stay published-only.
  ([#30](https://github.com/lemmon/garner-cms-php/issues/30))
- **`site.url(path, query)` and `$app->url(path, query)`** compose an
  absolute URL on the site: base URL, path, and a query encoded per RFC 3986.
  For endpoints and emailed links, which have no page `url()` to use.
  `site.url` with no arguments is unchanged.
  ([#17](https://github.com/lemmon/garner-cms-php/issues/17))
- **`$app->isDebug()`** reads `app.debug` for the engine and for app code.

### Changed

- **`page:show` finds drafts by id**, not only by route, so an agent holding
  an id reference to a draft no longer has to look up its route first.
  ([#30](https://github.com/lemmon/garner-cms-php/issues/30))

### Fixed

- **`app.debug` set from an env string no longer turns debug on.** A site
  config passing `Env::get('APP_DEBUG')` straight through gave `"false"`, which
  a cast read as true, showing debug error pages in production. `app.debug` is
  now read like `preview.drafts`: `"true"`, `"1"`, `"on"` and `"yes"` mean on,
  anything else off.

## [0.11.2] - 2026-12-14

### Added

- **`garner serve --host`** accepts connections from the local network, to open
  the site from a phone or another computer. A bare `--host` listens on every
  interface and prints this machine's network address as well; `--host <address>`
  listens on that address only. Requests still run as development, whichever
  address they come in on.
  ([#41](https://github.com/lemmon/garner-cms-php/issues/41))

## [0.11.1] - 2026-12-14

### Added

- **`ActionResult::success($data, $status, $fragment)`** re-renders the page
  after a successful action, with `$data` as `form`, so an htmx form can swap
  in a thank-you note. It replaces returning `failure()` with status `200`,
  which worked but read wrong.
  ([#43](https://github.com/lemmon/garner-cms-php/issues/43))

### Fixed

- **An htmx redirect to a `#fragment` of the page already open now reloads
  it.** `ActionResult::redirect('/#contact')` from `/` answered `HX-Redirect`,
  so the browser only scrolled to the anchor and the flash and new content
  never showed. It now adds `HX-Refresh`, so htmx reloads the page at the
  new anchor.
  ([#42](https://github.com/lemmon/garner-cms-php/issues/42))

## [0.11.0] - 2026-12-04

### Added

- **`garner serve`** runs the local development server, replacing the
  `php -S … vendor/garner/cms/boot/server.php` script every site copied. It
  uses the configured `app.paths.public` and prints its URL.
  - The port is `app.server.port` (default 8000). When it is taken, the next
    ones are tried, ten in total. `app.server.strict_port` makes a taken port
    an error instead.
  - `--port <port>` overrides the port for one run and is always strict.
  - Stopping the command stops the server, on `SIGTERM` too when PHP has the
    `pcntl` extension.
  - Typing `o` and Enter opens the site in the browser, and `--open` does so at
    startup. The shortcut needs the `pcntl` and `posix` extensions and is only
    offered in an interactive terminal.

  Existing scripts keep working. To switch `composer start` over, replace its
  `@php -S …` line with `@php vendor/bin/garner serve`.
  ([#39](https://github.com/lemmon/garner-cms-php/issues/39))

- **Browse all drafts locally** with `garner serve --preview-drafts`. Every draft,
  and everything beneath one, answers at its normal URL without a preview link,
  still with `X-Robots-Tag: noindex`. Listings are unchanged.
  - The option turns on the new `app.preview.drafts` setting for that run;
    `APP_PREVIEW_DRAFTS=1` in `.env.local` keeps it on.
  - It is off by default and never inferred from `debug` or the request's host.
    Don't set it on a deployed site.

  ([#22](https://github.com/lemmon/garner-cms-php/issues/22))

### Changed

- **`boot/server.php` reads the `GARNER_PROJECT_ROOT` environment variable**,
  as the CLI already does, before inferring the project root from the document
  root. A web root other than `public/` now works with the dev server.

- **`lemmon/validator` bumped to `^0.19` (was `^0.18`).** This is a breaking
  change for sites that call the validator's deprecated aliases, which 0.19
  removes. Rename `addValidation()` to `satisfies()`, `oneOf()` to `in()`, and
  the instance methods `allOf()` to `satisfiesAll()`, `anyOf()` to
  `satisfiesAny()`, and `not($validator)` to `satisfiesNone([$validator])`.
  The static `Validator::allOf()`, `Validator::anyOf()`, and
  `Validator::not()` are unchanged. The default message of `satisfiesNone()`
  differs from that of `not()`; the error code is the same.

## [0.10.0] - 2026-11-28

### Added

- **`asset()` Twig function** for the site's own static files in `public/`,
  such as the CSS and JavaScript a build step writes to `public/assets/`.
  `asset('assets/main.css')` returns `/assets/main.3f2a9c0d81be.css`: a
  short content hash goes in the filename rather than a `?v=` query string,
  which some CDNs leave out of the cache key. No file is copied: that URL
  names no file, so the request reaches Garner, which serves
  `public/assets/main.css` with
  `Cache-Control: public, max-age=31536000, immutable`, with support for
  HEAD, Range and `If-None-Match`. Because the file is served from its own
  directory, its relative references (a stylesheet's fonts, a module's
  imports) keep working.
  - The hash comes from the content, not the modification time, so a deploy
    that rewrites a file without changing it keeps its URL.
  - Only the current hash is served. Any other hash, such as one in a page
    cached before a deploy, gets an uncached `302` to the plain URL.
  - Only a fixed list of static types is versioned, each with its correct
    `Content-Type` and no charset, so `public/index.php` can't be read this
    way. A missing file or unsupported type gets the plain path.
  - The one server requirement: requests for missing files must reach the
    front controller, as they usually do.
  - A site's own `asset` function in `app/twig.php` takes precedence. In PHP,
    use `$app->staticAssets()->url()`.

  The README covers the details, and now also documents one-year cache
  headers for `/media/` on Apache and nginx.
  ([#13](https://github.com/lemmon/garner-cms-php/issues/13))

### Changed

- **`app.paths.*` accepts absolute paths.** A value starting with `/` is
  used as-is, so `storage/` can live outside the project, for example in a
  directory shared across releases (`runtime/` should stay per release: its
  route index records absolute page directories). Relative values resolve
  against the project root as before, the same rule `session.path`,
  `store.path`, `cache.path` and `twig.cache` already followed. CLI output
  shows an absolute path in full instead of cutting it short. The project
  root is now resolved through symlinks at boot, so under a
  `current -> releases/X` web root a relative `../` path counts from the
  release directory, as it already did in the CLI. One
  behavior change: a value with a leading slash meant as relative (such as
  `'/storage'`) used to resolve inside the project and is now absolute;
  drop the slash to keep the old meaning.
  ([#14](https://github.com/lemmon/garner-cms-php/issues/14))

### Fixed

- **Concurrent first requests no longer fail publishing media.** Two
  requests creating the same `public/media/` directory at once made the
  loser's `mkdir()` warning a 500 through Garner's error handler; the
  warning is now muted, and only a directory that still doesn't exist
  afterwards is an error.

## [0.9.0] - 2026-11-07

### Added

- **`cache:clear --templates` and `cache:clear --app`** clear one layer
  instead of both. A deploy needs fresh compiled templates, but usually not
  an empty application cache, and dropping that cache made the first views
  after a deploy recompute every expensive value (remote API responses,
  rendered fragments). `cache:clear` with no option, or with both, still
  clears both. The README and `llms.txt` deploy recipe is now
  `cache:clear --templates` followed by `reindex`.
  ([#10](https://github.com/lemmon/garner-cms-php/issues/10))

- **Custom routes in `app/routes.php` redirect trailing-slash requests and
  can receive the `Site`.** A request for `/custom/` now answers with a
  `308` to a registered `/custom` (query string and base path kept), as
  filesystem pages already did, instead of a `404` that forced every route
  to be registered twice. Handlers are called as `($app, $site)` when they
  declare a second parameter, receiving the same `Site` object controllers
  and templates get; the Site is loaded only for those, and one-argument
  handlers are called exactly as before. An existing handler with an
  optional second parameter of its own now receives the Site in it, and a
  second parameter typed as anything that can't hold a `Site` fails with an
  error naming the `($app)` / `($app, $site)` contract. A path registered
  with its own trailing slash is still matched exactly. The README gains a
  Custom routes section.
  ([#9](https://github.com/lemmon/garner-cms-php/issues/9))

- **`app.markdown.extensions` adds League CommonMark extensions to the
  `markdown` filter.** The renderer's extension set was fixed (CommonMark,
  GitHub-flavored, attributes), so footnotes or a custom code renderer meant
  building a second converter in the site and a filter of its own. Each
  entry is an extension class name, an extension instance, or a callable
  receiving the `Environment` (which may also return an extension),
  registered after Garner's defaults in order; entries naming a default are
  skipped. An extension's own settings (e.g. `footnote`) go alongside in
  `app.markdown`. An invalid entry fails at boot with an error naming its
  position; the extensions themselves are built on the first render, which
  also checks every `app.markdown` key, so a misspelled or invalid setting
  (previously ignored until read, or never) is reported against
  `app.markdown`.
  ([#11](https://github.com/lemmon/garner-cms-php/issues/11))

- **`first_paragraph` and `excerpt` Twig filters** for listing cards, search
  results and meta descriptions, which every site was writing for itself.
  `first_paragraph` renders a document's first top-level paragraph with
  text (headings, code blocks and image-only paragraphs are skipped;
  reference links still resolve); `excerpt(length = 160, ellipsis = '…')`
  returns plain text cut after a whole word, reading its input as HTML only
  when Twig knows it is safe, as `markdown`, `first_paragraph` and `raw`
  output is.
  `{{ content.main|first_paragraph|excerpt(160) }}` makes a meta
  description. There is no first-sentence filter, since sentence splitting
  breaks on abbreviations and decimals. Garner's filters now come from a
  Twig extension, so a site's own filter with the same name, registered in
  `app/twig.php`, still takes precedence.
  ([#2](https://github.com/lemmon/garner-cms-php/issues/2))

### Fixed

- **Top-level variables in project PHP files leaked into Garner's own
  scope.** `app/routes.php`, `+controller.php`, `+action.php`,
  `app/controllers/*.php`, `app/twig.php`, and `config/*.php` were each
  `require`d inside the method that went on to use its own locals, so an
  ordinary top-level assignment silently replaced them: a routes file
  that looped `foreach (... as $path)` made every request match the last
  route in the loop, shadowing the whole filesystem tree with no error.
  Each file is now loaded in an isolated scope via the new
  `Garner\Support\PhpFile::load()`. A side effect: `$this` (Garner's
  internal loader object) is no longer bound in those files, nor in
  non-static closures they return; use the arguments each callable
  receives (`$app` and friends) instead.
  ([#4](https://github.com/lemmon/garner-cms-php/issues/4))

- **Throwing `Garner\Core\NotFoundException` returned a 500, not a 404.**
  The class existed but nothing caught it. Thrown from a controller
  (`+controller.php`, `app/controllers/*.php`, `site.php`), an
  `+action.php`, or a custom route handler, it now renders the site's 404
  template with a 404 status, the same response as an unrouted path. The
  new `PublicSite::notFound($path)` builds that response for code outside
  filesystem routing.
  ([#6](https://github.com/lemmon/garner-cms-php/issues/6))

- **Collection helpers with a string key did nothing on page collections.**
  `sortBy('created')` kept the original order, `where('created', ...)`
  matched nothing, and `pluck('id')` returned only `null`, the README's own
  traversal example included. Illuminate resolves string keys by reading
  object properties, and `Page` exposed none. `Page` now answers key reads
  (`__get`/`__isset`) with an accessor first, in Twig's order (`x()`,
  `getX()`, `isX()`, `hasX()`), then freeform metadata, so every string-key
  helper works, dot paths into `content`/`meta` included. Templates
  gain the same reads: `page.nav` now returns the `nav` metadata value
  (previously `null`, or an error under `strict_variables`). Accessors keep
  resolving exactly as before. A key naming a method that takes parameters
  (`children`, `index`, `file`) is left to Twig's own method call, so
  `attribute(page, 'children', [true])` still passes its arguments; a key
  naming any method is never read from metadata, and `page.get(key)` still
  reads the raw value.
  ([#5](https://github.com/lemmon/garner-cms-php/issues/5))

- **`site.index()` / `page.index()` applied `sort` across every level of the
  tree, so a child could come before its own parent.** With `/x` at
  `sort: 1`, `/y` at `sort: 2` and `/y/child` at `sort: 1`, the index read
  `/x`, `/y/child`, `/y`. Whole-tree listings are now depth-first, each page
  followed by its own descendants, with `sort` then path ordering siblings
  at every level, which is what a sitemap or flat navigation expects.
  `page:list` uses the same order. This changes the order a site's
  existing index listings render in; `children()` is unchanged.
  ([#8](https://github.com/lemmon/garner-cms-php/issues/8))

- **The README and `llms.txt` showed CLI commands as `php bin/garner`,
  which does not exist in a site that installs Garner as a package.** Both
  now use `vendor/bin/garner`; the README notes that a checkout of Garner
  itself runs `bin/garner`.
  ([#7](https://github.com/lemmon/garner-cms-php/issues/7))

- **Nothing said where a site's own PHP classes belong.** The README and
  `llms.txt` now document `app/src/`, autoloaded as `App\`, keeping the
  site's classes apart from the lowercase entries Garner reads under `app/`.
  ([#12](https://github.com/lemmon/garner-cms-php/issues/12))

## [0.8.0] - 2026-10-14

### Changed

- **The Composer package is renamed from `lemmon/garner` to `garner/cms`.**
  The PHP namespace stays `Garner\`, so no code changes. `lemmon/garner` is
  abandoned on Packagist in favor of `garner/cms`; its existing releases
  (up to 0.7.0) stay installable. To migrate a site:

  ```sh
  composer remove lemmon/garner
  composer require garner/cms
  ```

  Then update the vendor path in `public/index.php`
  (`vendor/lemmon/garner/boot/web.php` → `vendor/garner/cms/boot/web.php`)
  and in the dev-server command (`vendor/garner/cms/boot/server.php`).

- **`lemmon/validator` bumped to `^0.18` and `visus/cuid2` to `^7`.** Validator
  0.18 adds `strict()` on associative and object schemas and
  `Validator::isInstance()`, and fixes `stdClass` coercion so a subclass's
  private properties are no longer copied through, plus `uniqueField()` so
  distinct resource handles are no longer reported as duplicates.

## [0.7.0] - 2026-09-30

### Added

- **Action-only endpoints**: a directory with `+action.php` and no page
  entry file now routes, even without a `+controller.php`. Previously a
  directory with only `+action.php` indexed as neither a page nor an
  endpoint and 404'd on every request, with `+action.php` never `require`d
  and no validator warning; that trap is now closed. Excluded from the page
  tree the same way a controller-only endpoint already is. An endpoint with
  no co-located `+template.twig` has no page to re-render a `failure()`/
  `invalid()` result into, so an action dispatched there must return a
  `RenderedResponse` or `ActionResult::redirect()` instead; returning either
  of the other two throws a `RuntimeException` at dispatch time instead of
  silently 404ing or crashing the renderer. Adding a `+template.twig` (see
  "Action-only endpoints" in the README) gives it something to re-render
  into, the same as a page action.

### Changed

- **Method dispatch is now strict and uniform on every route shape, with no
  exceptions**: a deliberate, opinionated simplification, not just an
  addition. Exactly two verbs are ever handled: `GET`/`HEAD` always belongs
  to the controller and/or the page template, `POST` always belongs
  exclusively to `+action.php` when one exists, and nothing else is ever
  dispatched. A controller is GET/HEAD only, full stop: it is simply never
  invoked for `POST` or any other verb, whether or not an action exists; a
  `POST` with no matching `+action.php` is a `405`, not a fallback to the
  controller. The old "controller rescues an unhandled verb with a
  `RenderedResponse`" fallback and "controller-only endpoints keep full
  method freedom" behavior are both gone. A verb neither side claims is
  unconditionally `405 Method Not Allowed` with an `Allow` header naming
  what the route does answer. This is a breaking change with no
  compatibility shim: a controller that branched on `POST` (or any other
  verb) to take over a response will no longer be reached for it. A
  controller is a `GET` pre-processor, never a router.

- **The root page's fallback id is now `home`, not `routes`.** A page with no
  explicit `id` inherits its directory name, which for the root was the
  content directory's own name (`routes` by default), an internal folder
  name nobody chose for a home page. The root now falls back to
  `PageMeta::ROOT_ID` (`home`); every other page is unchanged, and an
  explicit `id` still wins, the root's included. This is a breaking change
  for a site whose root `+page.json` has no `id`: `findById('routes')` (or
  anything else that stored that id) no longer resolves, and a `/home` page
  that also has no explicit `id` now collides with the root in the global id
  namespace: the index build rejects it and `validate` reports the
  duplicate. Give either page an explicit `id` to keep the old value or
  resolve the clash. The index schema version is bumped, so an existing
  `runtime/index.sqlite` re-derives the root row on the next request in
  either index mode, with no manual `reindex` needed.
  ([#1](https://github.com/lemmon/garner-cms-php/issues/1))

### Fixed

- **CLI inspection commands could report a stale index after a content
  edit.** With no `APP_DEBUG` set, the CLI has no host to infer development
  from, so the index mode defaulted to `locked`, which trusts the built
  index until a `reindex` or schema bump. `page:list`, `page:show`, and
  `page:preview --open` (for a page's cascaded hidden state) would then keep
  reporting ids, titles, and pages from before the edit, silently. They now
  check the index against the content tree before reading it, rebuilding
  only when something changed, via the new `ContentIndex::refresh()`. Web
  requests keep their configured mode. A rebuild the CLI triggers is written
  to the shared `runtime/index.sqlite` like `reindex`'s, so in a `locked`
  production deploy it also brings the web up to date with whatever content
  is on disk.

- **`site.index()` and `site.children()` returned nothing without a home
  page.** When `/` was a route endpoint (e.g. a root that only redirects) or
  had no entry at all, both returned an empty collection even though the
  pages beneath `/` were indexed and routable, so a sitemap built on
  `site.index()` came out empty with no error. Both now list those pages,
  with home first only when it exists. `children()` of `/` needed an index
  query change too: without a home page, top-level pages have no parent page
  to point at, so `ContentIndex::children('/')` now also matches pages with
  no parent. Results for a site with a published home page are unchanged.
  A draft home now also leads both lists when `drafts: true` is passed (it
  was previously left out, since `Pages::home()` never returned a draft;
  it now takes the same `drafts` flag as `find()`). `site.home` itself
  stays published-only. ([#3](https://github.com/lemmon/garner-cms-php/issues/3))

## [0.6.0] - 2026-08-20

### Added

- **`id:generate [--count=N] [--json]` CLI command**: prints one or more
  fresh ids from the project's configured `ids.generator`, the same
  primitive `page:create` calls internally. Useful from the shell or a
  script that needs an id without hand-rolling one in a format the project
  may not actually be configured for. `--count` accepts 1–10000.

- **`page:list [path] [--drafts] [--json]` CLI command**: read-only listing
  of the page tree (route path, id, title, draft/hidden state), optionally
  scoped to a subtree. Excludes route endpoints, the same way `site.index`
  and `children()` do. `--drafts` includes explicit drafts and pages hidden
  only by cascade from a draft ancestor, tagged `[draft]`/`[hidden]`
  respectively in the human-readable output. Reads the derived index
  directly (new `ContentIndex::listingRowForPath()`/`listingDescendants()`)
  rather than hydrating full `Page` objects, so listing cost scales with the
  index read, not with total site content, and a malformed sibling content
  file anywhere in the tree can't abort an unrelated listing.

- **`page:show <route-or-id> [--route] [--id] [--json]` CLI command**:
  inspects one page: resolved metadata (shown in full in both text and
  JSON output), content files paired with the key and Twig accessor each
  parses into (bracket notation for a key that isn't a valid Twig
  identifier, e.g. a double-extension file like `main.md.json`, which keys
  as the literal `main.md`, not the nested `content.main.md` dot-access it
  would otherwise look like), page-owned file assets with size/MIME
  type/sidecar metadata, and the template that would render it (a
  co-located `+template.twig`, the resolved named/default template, or the
  error if neither resolves). The bare argument tries both a route path and
  a stable id. A route lookup includes drafts, but the id fallback only
  resolves visible pages, matching `findById()`'s existing contract (the
  same one `Site::findById()` gives templates). It fails asking for
  `--route`/`--id` when both interpretations resolve to _different_ pages
  (a nested page's id happening to equal another page's route text) rather
  than silently guessing one. A route resolving to a controller-only
  endpoint reports it as such instead of page detail. Map-shaped values
  (page metadata, a file's sidecar metadata) serialize as a JSON object
  even when empty, rather than an empty object and an empty array being
  indistinguishable depending on whether any metadata happens to be
  present.

- **`page:draft <route> [--json]` / `page:publish <route> [--json]` CLI
  commands**: toggle a page's own `draft` flag without hand-editing
  `+page.json`. `page:draft` sets `"draft": true`; `page:publish` removes
  the key entirely (absence is what `PageMeta::isDraft()` and `page:create`
  already treat as published) rather than writing `false`. Both are no-ops
  that report the current state, not an error, when the page is already in
  the target state. Only edit a `+page.json` entry: a page backed by
  `+page.yaml`/`+page.yml` fails with a message naming the command, the
  same restriction `page:preview` already applies to its own mutations. The
  entry is decoded and re-encoded in JSON object mode rather than through
  the usual associative-array parse, so unrelated freeform metadata survives
  untouched: an empty `{}`/`[]`, a whole-number float, or an integer too
  large for a native int no longer change shape or lose precision on the way
  back to disk. Each successful write rebuilds `runtime/index.sqlite`
  immediately (rather than leaving it to the next request's freshness check),
  since two edits to the same page within one wall-clock second can otherwise
  hash to the same index fingerprint and leave a stale, wrong hidden state on
  disk. Neither command reports the pages a cascade hides underneath; see
  Open Question 2 in `docs/cli-next-steps.md`, resolved for these two
  commands specifically (inline) but still open for the rest of the family.

- **`store:add <key> <json>` / `store:count [prefix]` CLI commands**: round
  out the `store:*` family with the two gaps `docs/cli-next-steps.md` flagged
  as parity fills. `store:add` is the CLI twin of `Store::add()`: it inserts
  only when the key is absent and reports which happened through the exit
  code alone (`Command::SUCCESS` on insert, `Command::FAILURE`, with a
  message but no extra read, when the key already exists), so a script
  gets the atomic uniqueness answer `add()` provides instead of racing itself
  with a `store:get` check first. `store:count` prints a bare, undecorated
  integer, the same count `store:list --json | jq length` gives today, but
  without loading every value to get it.

### Fixed

- **Descendant traversal's subtree match was ASCII case-insensitive.**
  `page.index()`, `site.index()`, and `page:list [path]` all resolve
  descendants through `ContentIndex::descendants()`, which matched the
  route prefix with SQL `LIKE`, case-insensitive by default in SQLite. A
  scope path differing in case from an indexed route, or two routes on a
  case-sensitive filesystem differing only by case (`/blog` vs. `/Blog`),
  could pull an unrelated subtree into the results. Switched to a
  case-sensitive `substr()` comparison, the same technique `Store`'s own
  prefix queries already use for the same reason.

## [0.5.0] - 2026-08-17

### Added

- **`draft_preview` links**: a draft page carrying `"draft_preview": "<value>"`
  in `+page.json` answers at `/path?preview=<value>` instead of 404ing, with
  `X-Robots-Tag: noindex` on the response. A soft, unlisted-link gate for
  handing an unpublished page to a client for review, not a mechanism for
  protecting sensitive data; the value is a plain string and reuse across
  pages is expected. `Pages::find($path, drafts: true)` and
  `ContentIndex::rowForPath()` back the lookup; `Page::draftPreview()` exposes
  the stored value. Manage it with the new `page:preview` CLI command
  (`--set`, `--generate`, `--clear`, or no flag to report the current state).

- **`page:preview --open`**: a lighter-weight preview path alongside
  `draft_preview`: issues a one-time token for a draft page, stored only in
  the disposable application cache (never written to `+page.json`), and
  best-effort opens it in the local default browser (always printing the
  link too). The token is consumed on first use: `PublicSite` checks it via
  a new `PublicSite::EPHEMERAL_PREVIEW_CACHE_PREFIX`-keyed lookup alongside
  the `draft_preview` check, and it can only ever be redeemed on the machine
  that generated it, since the cache file isn't shared across environments.
  `--base-url` (or `app.url`) supplies the origin to build the link from.
  Unused tokens are discarded after `app.preview.open_ttl` seconds (default
  `1800`), deliberately generous, since the TTL is housekeeping rather than
  a security boundary here.

- **`ActionResult::invalid($errors, values:, fragment:)`**: sugar for the
  `lemmon/validator` `tryValidate()` handoff: it passes the tuple's
  `list<ValidationError>` through as `form.errors` and the supplied validated
  value as `form.values`, without reshaping either. It defaults to 422 and
  accepts the same optional Twig fragment as `failure()`.

- **`Page::parent()` and `Page::ancestors()`**: resolve the page tree upward,
  mirroring `children()`/`index()`. `parent()` returns the nearest ancestor
  page; `ancestors()` returns the full chain as a `PageCollection`, root first.
  Plain grouping directories with no page entry are skipped. Home, endpoints,
  and orphaned or detached pages have no parent chain. The relationship is
  structural rather than visibility-filtered, so draft ancestors are included.

### Changed

- **`lemmon/validator` bumped to `^0.17` (was `^0.15`).** This is a breaking
  change for actions that use the validator directly. `tryValidate()` now
  returns a flat `list<ValidationError>` as its third tuple element instead of
  a nested array of message strings, and returns `[]` rather than `null` on
  success. `ValidationException::getErrors()` uses the same list;
  `getFlattenedErrors()` and `flattenErrors()` were removed. `FloatValidator`,
  `IntValidator`, `AssociativeValidator`, and `ObjectValidator` also changed
  coercion behavior. Check actions that index errors by field name, use the
  removed flattening helpers, or rely on coercion through those validators.

### Fixed

- **Draft visibility now cascades to descendants.** A page or route endpoint
  beneath a draft page now 404s and is excluded from normal lookups and
  listings, even when it does not declare `draft` itself. `drafts: true`
  includes both explicit drafts and descendants hidden by an ancestor.
  `Page::isDraft()` still reports only the page's own flag; the new
  `Page::isHidden()` reports the effective cascaded state, and
  `PageCollection::published()` / `drafts()` now use that state.

- **Development mode disabled Twig's compiled-template cache outright instead of
  only controlling its freshness.** The compiled cache now remains enabled by
  default in every environment; Twig's `auto_reload` recompiles changed
  templates in debug mode, while production continues to trust the cache.
  Setting `app.twig.cache` to `false` or `''` still disables it explicitly.

## [0.4.1] - 2026-08-03

### Fixed

- **A `.env` file with no `APP_ENV` set could silently flip a non-localhost deploy
  to `environment: "development"`.** Symfony Dotenv's `loadEnv()` always writes
  _some_ value into `$_ENV['APP_ENV']` when the file doesn't define it (its own
  cascade-file-selection default), and `boot/app.php` hardcoded that default to
  `'development'`. Since `config/app.php` only falls back to its host-based
  default ("production" unless `localhost`/`127.0.0.1`/`::1`) when `APP_ENV` is
  genuinely unset, Dotenv's injected value silently won instead, regardless of
  host or `.env` content, while `app.debug` (computed independently) stayed
  correctly `false`, a split-brain state. A production deploy with a `.env` that
  only sets `APP_URL` (as scaffolded) would run with `is_production === false`.
  `boot/app.php` now passes Dotenv's default based on the same host check
  `config/app.php` uses (extracted to `Env::isLocalhost()`), so both agree
  regardless of whether a `.env` file exists or what it contains, as long as it
  doesn't itself set `APP_ENV`.

## [0.4.0] - 2026-07-24

### Added

- **Disposable application cache**: `$app->cache()` stores recomputable
  site-wide values in a lazily created SQLite file under
  `runtime/cache/data.sqlite` (`app.cache.path` config). The small API provides
  `get()`, `set()` with optional TTL, `has()`, `remove()`, `remember()`, and
  `clear()`, plus callback-scoped `Application::withCache()` for tests. Values
  use trusted PHP serialization rather than JSON so empty arrays and objects,
  floats, and serializable application classes round-trip without shape loss.
  Closures, inspectable resources, recursive arrays, and values beyond bounded
  inspection limits (64 nesting levels, 100,000 arrays and objects) are
  rejected; objects with opaque custom serialization
  state remain responsible for making that state resource-free. Expired,
  corrupt, or class-incompatible rows behave as misses and are removed with
  cursor-safe conditional cleanup, so a concurrent refresh is not deleted;
  `has()` answers from a row's presence and expiry alone, without decoding
  the payload. Deprecations and notices raised by a value's own serialization
  hooks are tolerated, not treated as failures or corruption. The database is
  owner-only from the moment it is created, hardened before it is opened for
  reads or writes, symlink-resistant runtime state, and safe for concurrent
  complete writes; `remember()` deliberately does not add a single-flight
  lock.

### Changed

- **`cache:clear` now clears application values as well as compiled Twig
  templates**, making it the single deployment command for disposable caches.
  Each layer is attempted independently; a failure is reported with a nonzero
  exit status without preventing the other layer from being cleared. This is a
  breaking change for scripts invoking `cache:clear`: previously the command
  had no way to fail and always exited 0, so a caller that doesn't check the
  exit code should start doing so.

## [0.3.0] - 2026-07-07

### Added

- **`Request::queryParam(name, default = null)` and `Request::queryParams()`**:
  parsed query-parameter accessors, closing the gap that forced userland
  into `parse_str($request->queryString(), ...)` plus hand-rolled
  `is_string()` guards for something as routine as reading `?uuid=...`.
  `queryParam()` returns the parameter as a string, or the default when it
  is absent, or arrives in a non-scalar shape like `name[]=x`, which reads
  as absent rather than throwing, the same untrusted-input policy `cookie()`
  already established. `queryParams()` returns the whole parsed query as an
  array (nested names like `filter[a]` arrive as arrays), the shape a schema
  validator consumes in one call, mirroring how `form()` already serves
  the request body. `queryString()` keeps returning the raw string verbatim;
  that remains the right surface for URL reconstruction (canonical
  redirects), just not for parameter reads.

- **Key-value store**: `$app->store()` gives actions and controllers
  durable site-wide storage: string keys, JSON values, backed by a single
  SQLite file (`storage/store.sqlite`, `app.store.path` config) created
  lazily on first write. This is the "keep something" half of the action
  layer: a notify-me form finally has somewhere framework-provided to put
  its email addresses instead of bring-your-own PDO. `add()` is the
  uniqueness primitive (atomic insert-if-absent, `false` when the key
  exists, with no check-then-insert race between concurrent POSTs), `set()` is
  the upsert, and `get()`/`has()`/`remove()` match the `Session` surface
  exactly. `items(prefix)` lists a key namespace as an Illuminate
  Collection keyed by full key; `count(prefix)` answers "how many" without
  loading values. Multi-item data follows a one-key-per-item convention
  (`email:<hash>`), with key construction deliberately left in userland.
  The value contract is "JSON-encodable in, decoded value out": objects
  come back as arrays by contract, non-encodable values throw, and
  whole-number floats are preserved on write
  (`JSON_PRESERVE_ZERO_FRACTION`). Unlike `runtime/index.sqlite` the store
  file is canonical, not rebuildable (back up `storage/`), and shared-host
  hardening matches the sessions feature: the file is kept owner-only
  (0600, re-asserted on each process's first write, so a pre-created or
  crash-orphaned file self-heals, and a write fails rather than proceed
  when the file cannot be tightened, e.g. a writable file another local
  user planted) and a created storage directory 0700, since store values
  are site data (possibly personal), and Garner refuses to open the store
  through a symlink: another local user must not be able to pre-create
  `store.sqlite` as a link and redirect writes to a path they chose. Reads treat a file whose schema doesn't exist yet (the
  brief window a concurrent first write opens, or an empty pre-created
  file) as "nothing stored" rather than erroring on the missing table.
  Deliberately
  a key-value store, not a database layer: no queries into values, no TTL,
  no multiple stores; a site that outgrows it brings its own PDO. Values
  sit as plain-TEXT JSON, inspectable via `sqlite3` or the new console
  commands `store:list [prefix] [--json]`, `store:get <key>`,
  `store:set <key> <json>`, `store:remove <key>`. Testable via
  `Application::withStore()` (same callback-scoped shape as
  `withSession()`). See `docs/key-value-store-next-steps.md`.

### Changed

- **`Request::query()` renamed to `queryString()`, `Request::baseUrl()` to
  `origin()`**: two naming traps removed while the API can still break
  freely. `query()` returning the raw string while the new `queryParams()`
  returns the parsed array left the two most confusable names carrying the
  biggest semantic difference (and pointed the wrong way for anyone
  expecting Laravel's parsed `query()`); `queryString()` says exactly what
  it holds. `baseUrl()` sounded like `basePath()`'s full-URL sibling,
  suggesting `https://example.test/blog` for a subdirectory install, when
  it actually returned only `scheme://host`; `origin()` is the standard
  web-platform term for exactly that value and can no longer be misread as
  including the base path. Behavior of both methods is unchanged.

## [0.2.0] - 2026-07-05

### Added

- **Sessions**: `$app->session()` gives controllers and actions per-visitor
  key/value state: `get()`, `set()`, `remove()`, `flash()`/`consumeFlash()`
  (a value readable on the next request only, answering the
  Post/Redirect/Get flash-message gap), `regenerate()` (rotate the session
  id, e.g. after a future login feature authenticates someone), and
  `destroy()`. Activation is lazy and explicit: nothing is written and no
  cookie is sent until a request actually calls `set()`, `flash()`, or
  `destroy()`, so a plain content page stays exactly as stateless and
  cache-friendly as before. An incoming session cookie is only trusted when
  it names a session Garner itself issued (`SessionStore::exists()`); an
  unrecognized or tampered id is never adopted, preventing session
  fixation. Session ids come from a dedicated CSPRNG generator
  (`SecureRandomIdGenerator`, 128 bits via `random_bytes()`), deliberately
  independent of `app.ids.generator`: that setting scaffolds content ids
  and may be made predictable, but a session id is a bearer token.
  Persistence is pluggable via `app.session.store` (same shape as
  `app.ids.generator`); the built-in `FileSessionStore` keeps one file per
  session under `storage/sessions`, with no extra dependency. The directory is
  created owner-only (0700) and files are chmod'd 0600 before becoming
  visible: session files hold per-visitor state and their names are the
  bearer-token ids, so other local users on a shared host must not see
  them. Writes go to a unique temp file renamed into place, so a
  concurrent read (or `session:gc`) always sees a complete file, never
  empty or half-written. Session files use
  PHP's `serialize()`/`unserialize()` rather than JSON: JSON carries known
  PHP round-trip hazards (whole-number float precision, objects silently
  decoding as plain arrays) that don't matter for hand-edited content but do
  for values stored blindly; `unserialize()` reads with
  `allowed_classes: false` to avoid PHP object-injection risk from a
  corrupted or tampered file. Sweep expired
  sessions with the new `php bin/garner session:gc` command. This is a
  generic primitive, not a "logged-in user" concept; see
  `docs/sessions-next-steps.md`.

- **Template fragments for htmx failure re-renders**:
  `ActionResult::failure()` accepts an optional `fragment` naming a Twig
  block in the page template. On an htmx POST (`HX-Request`), the failure
  answers with just that block, rendered with the same rebuilt context as
  the full re-render (read-side controller data plus `form`) and the same status,
  so the form swaps in place instead of receiving a whole page. Without a
  fragment (or for plain browser POSTs) the full-page re-render is
  unchanged. This is the htmx "template fragments" pattern: the fragment
  lives inside the page template it belongs to
  (`renderPageFragment()` on the renderer), no separate partial file. Note
  htmx does not swap 4xx responses out of the box; a site returning 422
  failures to htmx forms opts in via the documented `htmx-config` meta tag
  (see README).

- **Page actions (`+action.php`)**: a page's write-side POST handler, kept
  separate from the read-side `+controller.php`. The file returns a callable
  with the controller contract plus the request prepended,
  `(Request, Page, Site, Application)`, and produces either an
  `ActionResult` or a full `RenderedResponse` (JSON, fragments, custom
  headers, e.g. answering `isHtmx()` requests), and `form` is reserved for
  the action layer: `null` outside a failure re-render, with controller data
  unable to override it. `ActionResult` has two
  constructors: `failure(array $data, int $status = 422)` re-renders the page
  with the data available to the template as `form` (the re-render behaves
  exactly like the page's GET render plus `form`: read-side controllers see
  the request as a true GET (`Request::asGet()` via
  `Application::withRequest()`) with the submitted payload dropped (no form
  fields, files, body, or Content-Type), so controllers that branch on the
  method or build context from the request body contribute their normal
  context instead of reacting to the already-handled POST), and
  `redirect(string $location, int $status = 303)` answers Post/Redirect/Get
  (`RenderedResponse::redirect()` keeps its method-preserving 308 default for
  canonical redirects) and is htmx-aware: an htmx POST (`HX-Request`) gets
  `204` + `HX-Redirect` instead of a `3xx`, so htmx navigates the whole page
  rather than swapping the redirect target into the form's `hx-target`.
  Page dispatch is now method-aware: `form` is always
  defined in page render context (`null` on plain GET, so templates never
  depend on lax `strict_variables`), `HEAD` routes like `GET`, and a verb the
  page cannot answer returns `405 Method Not Allowed` with an `Allow` header
  (`GET, HEAD`, plus `POST` when an action exists). Compatibility is kept:
  before the 405, the page's controllers run (a controller that answers the
  verb with a `RenderedResponse`, for pre-action POST branching, still wins), and
  route endpoints keep full method freedom. The origin-check CSRF default
  protects actions automatically. Prototyped end to end on a real notify-me
  email-capture form per `docs/form-actions-next-steps.md`.

- **Origin-check CSRF protection, on by default**: a POST carrying a form
  content type (`application/x-www-form-urlencoded`, `multipart/form-data`,
  `text/plain`: the three a cross-site HTML form can send without a CORS
  preflight) is rejected with a plain 403 when the browser-declared origin
  does not match the request's own origin. `Sec-Fetch-Site` is consulted
  first (`same-origin` / `none` pass, anything else rejects): the browser
  computes it itself and it is scheme-independent, so it stays correct behind
  proxies that hide the original protocol. The `Origin` header (mismatched or
  `null` rejects) is the fallback, with one tolerance: an `https` origin
  matches an `http` base URL on the same host, covering TLS-terminating
  proxies that don't forward `X-Forwarded-Proto`. Stateless (no sessions or
  tokens) and enforced in the router, so pages, endpoints, and custom routes
  are covered alike. Requests with neither header (curl, webhook deliveries)
  pass: they carry no victim's browser credentials, and blocking them would
  break non-browser form posts. It is a softer default than SvelteKit's strict
  origin equality. JSON APIs are unaffected. Disable with
  `app.csrf.check_origin => false`.

- **Request helpers**: the `Request` facade grows the read surface the action
  layer needs: `header()` and `cookie()` (case-insensitive names, default
  fallback; a cookie a client sends in a non-scalar shape like `name[]=x`
  reads as absent rather than throwing, since it is malformed client input, not an
  application error), `body()` (raw), `form()` (parsed form fields), `json()` (decoded
  body; empty array for an empty body, `JsonException` on malformed input),
  `file()` returning a Garner-styled `UploadedFile` (client-supplied name and
  MIME type flagged untrusted, `moveTo()` to accept the upload; validity and
  size are captured up front so they still describe the submission after the
  move), and `isHtmx()` for htmx's `HX-Request` marker. `Request::create()`
  accepts form parameters, cookies, files, and a raw body for tests. The
  request is reachable in controllers today via `$app->request()`; prefer it
  over PHP superglobals.

- **Response headers and cookies**: `RenderedResponse` gains `withHeader()` and
  `withCookie()` (immutable copies, chainable), with `header()` and `cookies()`
  accessors. Cookie defaults are the safe baseline: session lifetime, whole-site
  path, HttpOnly, SameSite=Lax. The response is backed by an HttpFoundation
  response internally (never exposed), and emission goes through a single
  `send()` path, and the static `Garner\Core\Response` helper is gone. Existing
  constructors and accessors are unchanged, and headers stay verbatim:
  HttpFoundation's Cache-Control heuristics are disabled, so a response carries
  no Cache-Control unless one is set (setting ETag / Last-Modified / Expires
  does not add one), and an explicit value like `public, max-age=60` is sent
  as given instead of being rewritten with `private`.

### Changed

- **`Garner\Core\Request` is now instance-based**: a Garner-styled facade over
  `symfony/http-foundation` (new dependency) instead of six static helpers over
  superglobals, per the decision in `docs/form-actions-next-steps.md`. The
  instance lives on the application (`Application::request()`, built from
  globals on first use, injectable via the constructor for tests and custom
  boot), so request-dependent code is testable without mutating `$_SERVER`.
  The surface stays small and bare-accessor styled: `method()`, `path()`,
  `query()`, `basePath()`, `baseUrl()`, `isHttps()`, plus the `fromGlobals()` /
  `create()` factories. The unused `getInput()` / `getPayload()` helpers are
  gone; body and form accessors return with the action-layer work. At web root
  behavior is unchanged: the query string is preserved verbatim for canonical
  redirects, and scheme inference still honors `X-Forwarded-Proto`. Under a
  front-controller base path (a subdirectory install, or the script addressed
  directly), `path()` now yields the route path with the base stripped, and
  canonical redirects re-attach the base so they stay inside the app.

### Fixed

- **Symlinked package installs load the right autoloader**: `boot/web.php`
  now prefers `GARNER_PROJECT_ROOT` when locating `vendor/autoload.php`. PHP
  resolves `__DIR__` through symlinks, so with Garner installed as a symlinked
  Composer `path` repository the boot found Garner's own development `vendor/`
  and silently loaded it instead of the consumer project's, dropping the
  project's classes and dependencies. The constant is set by the entry script
  or derived from the document root, so it survives symlinks; the previous
  core-relative candidates remain as fallbacks for Garner's standalone use.
  The consumer `public/index.php` recipe is now documented in the README.

## [0.1.0] - 2026-07-03

Initial implementation of the agent-first, flat-file CMS.

### Added

- **Filesystem routing**: the directory tree under `routes/` defines the route
  tree (`routes/+page.json` → `/`, `routes/blog/post/+page.json` → `/blog/post`).
  Directories without an entry file are non-routable containers whose children
  still route.
- **Canonical paths**: route paths have no trailing slash (root `/` excepted).
  Slash variants of a routable path (`/about/`, `/about////`) answer with a
  permanent redirect (308, query string preserved) to the canonical form instead
  of serving duplicate content; non-routable paths 404 without redirecting.
- **Route endpoints**: a directory with a `+controller.php` but no entry file is
  a routable endpoint: it dispatches its controller (the same
  `(page, site, app)` contract) but carries no metadata and is excluded from the
  page tree (`site.index`, `children`, `findById`). Ideal for `sitemap.txt`,
  feeds, and JSON APIs that should not appear as content pages.
- **`+page.json` entry contract**: the only constrained file, with no required
  fields; optional `id`, `template`, `draft`, `sort`, and `created` are
  shape-validated when present (via `lemmon/validator`), and all other keys are
  kept as freeform metadata. `+page.yaml` / `+page.yml` are accepted alternatives.
- **Derived SQLite route index**: a rebuildable cache at `runtime/index.sqlite`
  (the files stay canonical). Freshness mirrors Twig: rescans on change in
  development, trusts the built index in production; configurable via
  `app.index.mode`. Built atomically with a content fingerprint check, plus a
  `schema_version` marker so an index built under an older Garner version
  self-heals (rebuilds) on the next request in either mode, instead of failing
  once the code and the stored schema disagree. See `docs/index-freshness.md`.
- **Identifier generation**: CUID2 by default, with `ulid`, `uuid_v4`,
  `uuid_v7`, a callable, or a custom generator class also supported. An explicit
  `id` wins, otherwise it is inherited from the directory name; global uniqueness
  is enforced at index-build time.
- **Draft / published model**: a `draft` boolean is the single core publication
  state; drafts return 404 and are excluded from listings. Finer visibility is
  left to freeform fields filtered with the query API.
- **Query API via Laravel Collections**: traversal returns a `PageCollection`
  (extending `illuminate/collections`) with the full collection API plus
  `published()` / `drafts()`. Listings exclude drafts by default and are ordered
  by `sort` then path; `children(drafts: true)` includes drafts.
- **Traversal and references**: `site.home`, `site.children`, `site.index`,
  `page.children`, `page.index`, and `findById()` to resolve a stable id to its
  current page (surviving moves).
- **URLs and paths**: across the API, `url()` is an absolute URL and
  `path()` is a route path. `site.url()` returns the site base URL
  (`scheme://host`, no trailing slash), inferred from the request and overridable
  with the `app.url` config / `APP_URL` env; resolved once per request by
  `Application::siteUrl()`. `page.url()` returns the page's full URL (base URL +
  route path), ready for hrefs, sitemaps, `og:url`, and canonical links;
  `page.path()` is the bare route path (the page's routing identity).
- **Files & media**: non-content files beside a page entry are page-owned assets,
  reached with `page.file('photo.jpg')` and `page.files()` (a `FileCollection` with
  an `images()` filter). Optional sidecars (`photo.jpg.json`) carry metadata and are
  never created automatically. `file.url()` publishes the file into the gitignored
  `public/media/<hash>/` directory and returns a content-hashed, immutable URL; the
  web server then serves it directly. See `docs/media-handling.md` for the design and
  the deferred questions (cache/proxy interaction, garbage collection, loose/site
  assets, private streaming, thumbnails).
- **Rendering**: Twig templates resolved by the page's `template` field (falling
  back to `default`), Markdown through `league/commonmark` exposed as a
  `markdown` filter, and a `dump()` extension. Co-located `+template.twig` (a
  page's own view, able to extend shared templates) and `+controller.php`
  (returns context data to merge, or a `RenderedResponse` to bypass Twig, e.g.
  JSON) override the template-based defaults.
- **Error handling**: status-aware error rendering with optional `error.twig` /
  `404.twig` templates and a built-in generic fallback; verbose debug pages in
  development.
- **Project layout**: `routes/` (the page tree), `app/` (developer templates,
  controllers, `routes.php` custom routes, favicon), `config/`, `public/` (web
  root), `runtime/` (disposable cache), and `storage/` (persistent state).
- **CLI** (`bin/garner`, built on `symfony/console`): `reindex` (rebuild the
  index), `cache:clear` (delete the compiled Twig template cache; a production
  deploy runs it together with `reindex` to refresh both derived caches),
  `validate` (read-only whole-tree integrity check; `--json`), and
  `page:create` (scaffold a page directory and `+page.json`; `--title`,
  `--template`, `--draft`, `--dry-run`, `--json`).
- **Site-wide extension hooks**: `app/controllers/site.php` provides shared
  template context for every rendered page (same `(page, site, app)` contract;
  must return an array; page-controller keys win on conflict), and `app/twig.php`
  extends the Twig environment (returns a callable
  `(Environment, Application): void` registering functions, filters, or globals)
  for render-time computation templates own, e.g. values derived from
  block-overridable titles.
- **Dotenv**: an optional `.env` in the project root populates `$_ENV` before
  config loads (via `symfony/dotenv`, wired into the shared boot factory so web
  and CLI behave identically). The Symfony cascade applies (`.env`, `.env.local`,
  `.env.{APP_ENV}`, `.env.{APP_ENV}.local`) and real environment variables always
  win over file values. Convention: gitignore `.env`, commit a `.env.example`.
- **Tooling**: a single `composer check` gate running Mago (format + lint),
  PHPStan (level 7), and PHPUnit.

[Unreleased]: https://github.com/lemmon/garner-cms-php/compare/v0.14.0...HEAD
[0.14.0]: https://github.com/lemmon/garner-cms-php/compare/v0.13.0...v0.14.0
[0.13.0]: https://github.com/lemmon/garner-cms-php/compare/v0.12.0...v0.13.0
[0.12.0]: https://github.com/lemmon/garner-cms-php/compare/v0.11.2...v0.12.0
[0.11.2]: https://github.com/lemmon/garner-cms-php/compare/v0.11.1...v0.11.2
[0.11.1]: https://github.com/lemmon/garner-cms-php/compare/v0.11.0...v0.11.1
[0.11.0]: https://github.com/lemmon/garner-cms-php/compare/v0.10.0...v0.11.0
[0.10.0]: https://github.com/lemmon/garner-cms-php/compare/v0.9.0...v0.10.0
[0.9.0]: https://github.com/lemmon/garner-cms-php/compare/v0.8.0...v0.9.0
[0.8.0]: https://github.com/lemmon/garner-cms-php/compare/v0.7.0...v0.8.0
[0.7.0]: https://github.com/lemmon/garner-cms-php/compare/v0.6.0...v0.7.0
[0.6.0]: https://github.com/lemmon/garner-cms-php/compare/v0.5.0...v0.6.0
[0.5.0]: https://github.com/lemmon/garner-cms-php/compare/v0.4.1...v0.5.0
[0.4.1]: https://github.com/lemmon/garner-cms-php/compare/v0.4.0...v0.4.1
[0.4.0]: https://github.com/lemmon/garner-cms-php/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/lemmon/garner-cms-php/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/lemmon/garner-cms-php/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/lemmon/garner-cms-php/releases/tag/v0.1.0
