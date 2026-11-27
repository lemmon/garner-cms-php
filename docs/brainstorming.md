# Garner brainstorming

> [!IMPORTANT]
> Everything in this document is fluid. These ideas are first-draft general principles, not settled requirements, architecture decisions, or compatibility promises. We expect to test, revise, replace, or discard them as Garner develops and we learn what works.

This document is a running record of early product thinking. Examples, names, formats, commands, and conventions are illustrative unless a later decision record explicitly marks them as accepted.

## 2026-06-19 — Finding Garner's edge

Garner began as an attempt to build a PHP CMS in the spirit of Kirby. The initial direction was effectively another flat-file CMS in that mold. That alone is not a meaningful product edge.

The more promising direction comes from how content work is changing: a growing share of writing, editing, structuring, and maintenance now happens through LLMs and AI agents. A new CMS should treat agents as first-class collaborators rather than adding an AI feature to a conventional administration panel.

Many projects—especially smaller sites—do not need an administration panel at all. For those projects, an agent-friendly content layer may be the primary interface. A graphical administration panel should be optional, not the center of the system.

### Working product thesis

Garner is a content system designed for humans and AI agents to work with the same content safely and seamlessly.

Its differentiation should come from the content model, interfaces, and workflows that make agent-driven content operations natural—not merely from being another flat-file PHP CMS.

### Early principles

- Agents are first-class clients, not an integration added later.
- Content remains understandable and editable without Garner-specific tooling.
- The administration panel is optional and can be introduced only when a project needs it.
- Small sites should remain simple to create, operate, and deploy.
- Agent actions should be inspectable, attributable, and reversible.
- Architecture should follow the product advantage; cleaner internals alone are not the product.

### Questions to explore

- What does an agent-native content interface look like: files, a CLI, an API, MCP, or a combination?
- What is the source of truth for content?
- How should Garner expose schemas and project context so an agent can make valid changes?
- How are validation, previews, drafts, approvals, and publishing handled?
- How should an agent describe its intent and record the changes it made?
- What permissions and safeguards are needed for autonomous content operations?
- Can Garner work without a running application or database for the smallest sites?
- Which responsibilities belong to the CMS core, and which belong to optional adapters or interfaces?
- Is PHP still the right implementation choice once the product is defined around agents rather than around a traditional CMS runtime?

### Current non-goal

Do not begin by recreating Kirby feature-for-feature. Compatibility or familiar concepts may eventually be useful, but they should not define Garner's direction.

## 2026-06-19 — Design influences and different trade-offs

Kirby is a well-loved, mature flat-file CMS, and it shaped a lot of Garner's early thinking. Garner is aiming at a different goal—content that humans and agents work with side by side—so it makes some different trade-offs. The contrasts below are about fit for that goal, not shortcomings in Kirby.

### Keep content independent of any administration panel

Kirby pairs flat-file storage with a rich administration panel, and much of its workflow is built around that panel.

Garner keeps content independent from any administration interface. A panel can be one client of the content system, but it should not dictate the storage format or core model.

### Prefer standard, composable content formats

Kirby stores content in its own text format, with structured data often expressed as JSON within it. That works well inside Kirby's own tooling.

Because Garner wants content to be legible to general-purpose tools and agents without product-specific knowledge, it leans the other way:

- favor formats people and machines already understand;
- let general-purpose editors and tools read the files directly;
- keep structured data structured rather than embedded inside another format;
- avoid requiring product-specific syntax to read or change content safely.

Garner should prefer established, composable formats with mature parsers and tooling.

### Keep ordering separate from storage paths

Kirby represents page order with numeric directory-name prefixes, so reordering a page renames its directory and changes its path.

Garner keeps ordering metadata separate from stable page identity and storage paths, so reordering a page stays a small, semantic change in version control.

### Make page type explicit

Kirby derives the template or page type from the content filename.

Garner represents page type explicitly in content metadata or a schema declaration. A page keeps a stable identity regardless of its type, template, title, slug, or position, and changing its type does not rename files.

### Make the system self-describing for agents

A defining goal for Garner is to be legible to an agent. An agent should be able to discover:

- the available content types and their schemas;
- the relationships between content items;
- validation and publishing rules;
- available operations and their consequences;
- project-specific instructions and terminology;
- the current state and history needed to make a safe change.

### Derived design constraints for Garner

- Use stable identifiers and stable storage paths.
- Keep order, slug, type, and presentation separate from identity.
- Use standard formats that humans, agents, and existing tools can parse.
- Avoid nested serialization and embedding one content format inside another.
- Make the core content model independent of an administration panel.
- Provide a machine-discoverable schema and capability interface.
- Optimize version-control diffs for semantic changes rather than storage mechanics.

## 2026-06-19 — Filesystem routing inspired by SvelteKit

SvelteKit offers a useful model for making application structure visible through ordinary files and directories. Garner could combine that clarity with the strengths of a flat-file CMS.

### One predictable route entry point

SvelteKit uses `+page.svelte` as the recognizable entry point for a page route. Garner could use `+page.json` as the content entry point:

```text
content/
├── +page.json
├── about/
│   └── +page.json
└── contact/
    └── +page.json
```

The filename is stable and has one meaning: this file defines the content for the route represented by its directory. Unlike deriving the page type from a filename, `+page.json` would not encode the content type. Type and other metadata would be explicit inside the document.

```json
{
  "$schema": "../../schemas/page.json",
  "id": "01JABC...",
  "type": "page",
  "title": "About"
}
```

This makes routes easy to recognize and gives editors, validators, and agents a standard structured format.

### Filesystem-defined routes

The directory tree can define the public route tree:

```text
content/blog/+page.json          → /blog
content/blog/archive/+page.json  → /blog/archive
```

Dynamic segments could follow SvelteKit's bracket convention:

```text
content/blog/[slug]/+page.json   → /blog/:slug
```

This creates a compact routing vocabulary that is visible without loading Garner or reading a separate routing configuration.

### Route is not identity

Filesystem routing introduces a deliberate distinction:

- The directory path determines where content is routed.
- The `id` inside `+page.json` determines what the content item is.
- The `type` determines its schema and capabilities.
- Ordering is separate metadata and does not alter directory names.

Moving a page may change its route and file path, but it should not change its identity. References should therefore use stable IDs rather than filesystem paths wherever practical.

### Dynamic routes need a content-resolution model

A dynamic route such as `[slug]/+page.json` describes a route pattern, but it does not by itself answer where individual entries live or how `slug` resolves to one of them. Possible models include:

1. Each concrete entry has its own route directory, and bracket routes are used only for application-controlled resolvers.
2. A dynamic route points to a collection stored elsewhere and resolves entries by a field such as `slug`.
3. Entries live below the dynamic directory in a Garner-defined collection layout.

This should be decided before the filesystem convention becomes a storage contract.

### Questions to explore

- Does every route have exactly one `+page.json`, or can a route contain related content documents?
- Where does long-form prose live when JSON string escaping becomes unfriendly: inside JSON, in a referenced Markdown file, or in a sibling `+page.md`?
- Does `+page.json` contain content only, or can it also declare loaders, queries, redirects, and access rules?
- How does a dynamic segment discover and validate its parameter source?
- How are optional, rest, and grouped routes represented?
- Can a page exist without a public route?
- How should route moves and redirects be recorded?
- Which conventions should Garner share with SvelteKit, and which would create misleading expectations?

### Working direction

Use a filesystem route tree and a single, predictable `+page.json` entry point while keeping identity, content type, ordering, and relationships explicit and independent of filenames.

## 2026-06-19 — Initial product shape

Garner should combine a predictable route entry point with flexible, file-based content and a small set of useful automation tools.

### Route metadata in `+page.json`

Every page directory has one `+page.json` containing its identity and route-level metadata. Content does not need to be embedded in this file.

```json
{
  "$schema": "../../schemas/page.json",
  "id": "994d220e-d6e5-4e78-a445-ddca32720212",
  "type": "article",
  "createdAt": "2026-06-19T16:00:00Z",
  "title": "Example article",
  "template": "article.twig"
}
```

The metadata contract should remain small and explicit. Project schemas can add fields required by a particular content type.

### Multiple content files compose a page

A page directory may contain any number of content and data files:

```text
content/articles/example/
├── +page.json
├── main.md
├── introduction.md
├── conclusion.md
├── categories.json
└── options.toml
```

This avoids forcing every kind of content into one large document or serializing one format inside another. Each file can use the format best suited to its content:

- Markdown for prose and prose blocks;
- JSON for widely interoperable structured data;
- TOML or INI for configuration-like data;
- additional formats through adapters.

Garner should support a focused set of obvious formats by default and expose an adapter interface for others. Parsed files become named values available to the page renderer. For example, `main.md` could become `content.main` and `categories.json` could become `content.categories`.

The exact mapping rules need to remain predictable. File basename collisions, nested directories, front matter, unsupported files, and parse failures must have defined behavior.

### Twig by default, explicit response handlers when needed

Twig is the default rendering layer for HTML routes. A conventional page can select or inherit a Twig template and render the route metadata plus parsed content files.

Some routes need to return data or non-HTML representations. Garner should also allow a PHP response handler that can produce JSON, plain text, or another explicit response type.

Conceptually:

```text
+page.json → metadata and route configuration
*.md/json/toml/ini → parsed page content
*.twig → default HTML presentation
PHP handler → programmable response when templating is insufficient
```

The PHP handler should return a defined response abstraction rather than relying on arbitrary output buffering. Its contract should cover status, headers, content type, and body.

Questions still to settle:

- Is the handler conventionally named `+page.php`, referenced by `+page.json`, or both?
- Does a Twig template live beside the content or in a shared templates directory?
- How does template inheritance work across nested routes?
- Can one route negotiate multiple representations, such as HTML and JSON?
- What context and services may a PHP handler access?

### CLI as an automation layer

Editing content files directly should remain a supported primary workflow. The CLI exists for operations where automation prevents boilerplate, mistakes, or inconsistent project state.

Creating a page is one such operation:

```shell
garner page:create path/to/page
```

It should create the route directory and a valid `+page.json`, including at least:

- a UUID v4 identifier;
- creation time in a documented machine-readable format;
- required defaults from the selected content type or schema.

The user or agent can then adjust ordinary fields and content files directly.

The CLI should cover common operations, not attempt to become the only interface to Garner. Likely responsibilities include:

- creating, moving, copying, and deleting pages safely;
- scaffolding a project and common structures;
- listing and inspecting pages, schemas, routes, and capabilities;
- validating metadata, content files, references, and route conflicts;
- invoking previews or builds;
- performing operations that must update references or redirects atomically.

Straightforward local edits should not require a command. Updating prose in `main.md`, changing a title, or editing a known JSON field is already easy for a person, script, or agent.

### CLI requirements for agents

To work reliably for both shell users and agents, commands should be:

- non-interactive by default or fully controllable with flags;
- deterministic and safe to repeat where practical;
- able to emit stable structured output, likely with `--json`;
- clear about changed files and validation errors;
- equipped with `--dry-run` for operations with broad effects;
- documented with stable exit codes and discoverable help;
- built from the same domain operations exposed to other interfaces.

### Emerging boundary

Garner owns the route tree, metadata contract, content parsing, validation, rendering context, and safe structural operations. Files remain the direct content interface. Twig, PHP handlers, the CLI, agents, and a possible future administration panel are clients of the same core model.

## 2026-06-19 — Project layout and deployment

Garner should have a conventional default layout while remaining deployable on constrained shared hosting.

### Default directories

```text
project/
├── content/          # Content files and filesystem routes
├── storage/          # Generated and local state, normally excluded from Git
│   └── cache/        # Disposable runtime cache
└── public/           # Public web root
    └── index.php     # HTTP entry point
```

Responsibilities:

- `content/` holds the route tree, `+page.json` metadata, and the files that compose each page.
- `storage/` holds generated, environment-specific, or local state that normally should not be committed. Projects may need selected persistent subdirectories, but `storage/cache/` must always be safe to rebuild.
- `public/` contains the HTTP entry point and assets that may be served directly by the web server.

The project scaffold should provide appropriate ignore rules and writable-directory checks for `storage/`.

### Deployment profiles

The preferred deployment points the server document root at `public/`:

```text
public/index.php
```

Garner should also support hosting where the document root cannot be configured. In that profile, the entry point can live at the project root:

```text
index.php
```

The selected layout should be configurable and scaffolded deliberately rather than detected through fragile runtime guesses.

Running without a separate public directory creates a security obligation: `content/`, `storage/`, configuration, dependencies, and source files must not become directly downloadable. Garner should generate server-specific deny rules where possible, validate the deployment, and clearly warn when it cannot establish that protection. The `public/` layout remains the recommended default.

Questions to settle:

- Which configuration value selects the public-root profile?
- Should the scaffold move files between profiles or generate the selected profile initially?
- Which web servers and shared-hosting configurations receive generated protection rules?
- How can `garner validate` detect accidentally public project files?
- Where do user-uploaded public media live, and how are private media kept outside the web root?

### PHAR distribution

A future Garner release could package the runtime as a PHAR archive. This would make deployment to basic hosting possible by uploading a small project plus one runtime file over FTP, without Composer or shell access on the server.

Potential shape:

```text
project/
├── content/
├── storage/
├── public/
│   └── index.php
└── garner.phar
```

PHAR support is not an initial priority. The architecture should avoid unnecessarily preventing it, but packaging, update strategy, signature verification, PHP extension requirements, and host compatibility can be designed after the core content and routing model is proven.

## 2026-07-02 — Endpoints cannot reference each other's URLs

Surfaced while building `/robots.txt` for the first consumer site. Its `Sitemap:`
line must be an absolute URL, but the sitemap is a route endpoint — invisible to
traversal and `findById` by design — so there is nothing to resolve. The
controller hand-composes `$site->url() . '/sitemap.txt'`.

For author-owned routes this is acceptable (you named the directory, you know the
path), and it is the only place the API currently hands back string concatenation
instead of an accessor. If endpoints multiply, the natural fix is a composition
helper in the `url()`/`path()` family — e.g. `site.url(path)` returning the base
URL joined with a path — rather than making endpoints traversable, which would
reintroduce the tree pollution the endpoint model exists to avoid.

Not planned; recorded so the gap is a decision, not an accident.

## 2026-07-02 — Form submissions / POST handling (assumptions, untested)

> Status: **superseded (2026-07-05).** The assumptions below were tested and the
> action layer shipped — see `docs/form-actions-next-steps.md` for the design
> record. How the open questions resolved: CSRF became the stateless origin
> check (not signed tokens or SameSite reliance); flash/PRG state became
> sessions (`docs/sessions-next-steps.md`); the `Request` niceties shipped via
> the HttpFoundation-backed rewrite — and `getInput()`/`getPayload()` were
> removed rather than kept; named actions stay deferred; form-created content
> remains future work. Assumption #1 held only partially: controller POST
> branching still works, but the real prototype (a notify-me email-capture
> form) motivated a dedicated `+action.php` layer in core rather than
> controller branching alone. Kept as written below for the historical record.

### Assumption: the existing controller contract is already the form contract

A form's target is just a controller — the page's own `+controller.php` or an
endpoint. PHP parses `application/x-www-form-urlencoded` and multipart bodies into
`$_POST` natively (the LAMP platform is the middleware), so a controller could
branch on the request method today:

- **Return an array** on validation failure → the same page re-renders with
  `errors` / `old` input in template context. Repopulated form, same URL.
- **Return `RenderedResponse::redirect($target, 303)`** on success →
  Post/Redirect/Get, using the redirect support built for canonical paths.
  `303 See Other` is the correct PRG status (client re-requests with GET).
- Validation belongs to `lemmon/validator`, already a dependency.
- The trailing-slash canonicalization uses **308** (method-preserving), so a
  `POST /contact/` survives the canonical redirect with its body intact — this
  was a deliberate reason to prefer 308 over 301.

Believed to work with zero core changes; **not yet exercised by any real form.**

### Open questions (decide before building)

1. **CSRF — the foundation decision.** Garner has no session story. Options:
   real PHP sessions (LAMP-native, heavyweight), stateless signed tokens
   (HMAC + timestamp, no server state), or relying on `SameSite=Lax` cookies for
   content-site forms. Whatever is chosen also answers question 2.
2. **Flash messages / repopulation across the PRG redirect** — needs one-request
   state (session or one-shot cookie).
3. **`Request` niceties** — `method()`, `post()` wrappers for testability;
   `getInput()`/`getPayload()` already cover JSON bodies.
4. **Form-created content** — a POST that writes a page into `routes/` is the
   "runtime content writes" future in `index-freshness.md`: Garner owns the
   write, so it invalidates the index inline. File uploads would flow into the
   page-owned-assets media model.
5. **Named form actions (SvelteKit-style `?/action`) vs. single-controller
   method branching** — branching is the simplicity-bias default until a real
   site proves it insufficient.

First real test candidate: a contact form on a consumer site, built with nothing
but a `+controller.php` and `$_POST`, to validate assumption #1 before touching core.

## 2026-07-23 — Image dimensions are hand-maintained in sidecar files

Surfaced while building a consumer site. `routes/hero.webp.json`, the sidecar for
`hero.webp`, hardcodes `width`/`height` by hand:

```json
{ "alt": "", "width": 3200, "height": 1800 }
```

These exist only so the template can set `<img width height>` for layout
stability — they are a fact about the file, not authored data, and nothing
keeps them honest: swap in a differently-sized `hero.webp` and the sidecar
silently lies until someone notices the shift on page load.

Reinforces O6 in `media-handling.md` ("richer image metadata (dimensions)"),
currently marked low priority. Not hypothetical — it's the shape every image
sidecar takes in a real site, so worth another look now that a consumer site
has hit it. `File` could plausibly compute and cache `width()`/`height()`
itself (via `getimagesize()` or an image library) rather than trusting a
value an author typed once and never revisits.

Not planned; recorded so the gap is a decision, not an accident.

## 2026-07-23 — Plain-text endpoints are more ceremony than payload

Surfaced while building `robots.txt`, `sitemap.txt`, and `humans.txt` for the
same consumer site — three `+controller.php` endpoints, same shape each time:

```php
<?php

declare(strict_types=1);

use Garner\Content\Page;
use Garner\Content\Site;
use Garner\Core\Application;
use Garner\Render\RenderedResponse;

return static function (Page $page, Site $site, Application $app): RenderedResponse {
    $lines = [/* ... */];

    return RenderedResponse::text(implode("\n", $lines) . "\n");
};
```

Two things repeat identically across all three, for content that's a handful of
lines each: the six-line header (`declare(strict_types=1)` + four `use` imports

- the closure signature), and `implode("\n", $lines) . "\n"` to join and
  terminate. None of the three touch `$page` or `$app` — they're declared only
  because the callable contract is positional (`Page, Site, Application`) and
  `$site` can't be reached without declaring the parameters ahead of it.

Three real files, identical unused params, identical manual join — a rule-of-
three case for _something_, though what's genuinely unclear. Candidates worth
imagining rather than committing to: a `RenderedResponse::lines(array $lines)`
that folds the join/trailing-newline idiom in; reflection-based parameter
binding so a controller can declare only the arguments it uses instead of a
fixed positional prefix. Neither is obviously right — the second in particular
cuts against "simple, inspectable" if it makes the calling contract implicit.

Not planned; recorded so the gap is a decision, not an accident.

## 2026-07-24 — Every app rebuilds the same two test-support classes

Surfaced while building a client app (private repository) — a multi-step
signup flow, and the first Garner app with a serious test suite. Its offline
HTTP-level suite rests on two support classes, and neither contains anything
app-specific:

- **`AppFactory`** — boot a real `Application` against the project's own
  `routes/`, `app/`, and `config/`: `ConfigLoader::loadMany()` over core +
  project config, dotenv, and a `putenv('MAILER_DSN=null://null')` guard so
  no test can trigger a real SMTP send.
- **`BrowserSession`** — drive a sequence of requests through one shared
  in-process session: `withRequest()` around `publicSite()->respond()`, plus
  a manual `attachSessionCookie()` after each dispatch so session writes
  persist exactly the way `Router::emit()` persists them.

The payoff argues for itself: 26 tests driving the real routes end to end in
~60ms — no server, no browser, no mocks. But building `BrowserSession`
required knowing engine internals no site author should have to discover
(that `attachSessionCookie()` is the persistence seam; the `respond()`
path/query/body contract). The seams themselves
(`withRequest`/`withSession`/`withStore`) are core API; the harness built on
them is currently userland folklore. The next app will copy-paste these two
files, and drift begins.

Candidate: a `Garner\Testing` namespace shipping both, or at minimum a
documented recipe in `llms.txt`. Highest-leverage item on this list — it
turns the engine's best property into something every site gets on day one.

Not planned; recorded so the gap is a decision, not an accident.

## 2026-07-24 — config() returns mixed, so every read is a cast

Surfaced while building the same client app. Every config consumer opens with
a cast: `(string) $app->config('mail.dsn')`,
`(array) $app->config('notify.recipients')`,
`rtrim((string) $app->config('api.base_url'), '/')` — a dozen occurrences
in one app, each papering over `mixed`. The engine does the same dance
internally (`is_string($configured) && $configured !== ''` in
`sessionCookieName()`, `sessionLifetime()`, `storePath()`, …). The failure
mode is silent: a misconfigured value coerces to `""` or `[]` and surfaces
later as puzzling behavior instead of failing loudly at the read.

Candidates: typed accessors in the `config()` family — e.g.
`$app->config()->string('mail.dsn')` / `->stringList(...)` / `->int(...)` —
which delete the cast at every call site and turn a wrong shape into an
immediate, named error. A boot-time config schema would be the heavier
alternative; probably over-machinery for the same payoff.

Not planned; recorded so the gap is a decision, not an accident.

## 2026-07-24 — Absolute URLs with query strings are hand-assembled

Surfaced while building the same client app. Its most security-sensitive URL
— an emailed link carrying a one-time token — is built by string
concatenation:

```php
$path = '/' . trim((string) $app->config('flow.confirm_path'), '/');
$url = $app->siteUrl() . $path
    . '?' . http_build_query(['uuid' => $uuid, 'secret' => $token], '', '&', PHP_QUERY_RFC3986);
```

This is the 2026-07-02 finding ("Endpoints cannot reference each other's
URLs") grown a second dimension: not just base-URL + path composition, but
query-string encoding, where a subtle mistake breaks a link a human never
retypes. The `site.url(path)` helper imagined there would now want a query
argument — `$app->url($path, ['uuid' => ..., 'secret' => ...])` — completing
the `url()`/`path()` family with the one composition apps actually perform.

Not planned; recorded so the gap is a decision, not an accident.

## 2026-07-24 — The validator-to-ActionResult marriage repeats verbatim

> Status: **implemented (2026-08-03).** `ActionResult::invalid()` now supplies
> the Garner-side handoff described below. Validate-and-transform remains a
> separate `lemmon/validator` concern.

Surfaced while building the same client app. Every validated form does the
same handoff, roughly eight times across two actions:

```php
[$valid, $data, $errors] = $schema->tryValidate($input);

if (!$valid) {
    return ActionResult::failure(['values' => $data, 'errors' => $errors], fragment: 'x');
}
```

Both halves are ours (`lemmon/validator`, Garner), so the seam is designable:
e.g. `ActionResult::invalid($errors, values: $data, fragment: ...)` as sugar
for the shape templates already expect.

A second finding from the same seam: a validation step that _derives_ a value
has no way to hand it back. The phone field parses into a normalized value
plus a country, and the action smuggles the result out of `satisfies()`
through a by-reference closure capture, then re-pipes it in. A
validate-and-transform step that can fail (a `map` whose exception/null means
invalid) would make that pattern honest — that one is `lemmon/validator`
roadmap rather than Garner's.

The Garner-side handoff is implemented; the validator transformation question
remains open on its own roadmap.

## 2026-07-24 — One page, one POST: multi-step flows multiplex intents by hand

Surfaced while building the same client app. Its confirmation page is a
state-machine wizard — OTP resend, OTP verify, details, completion — and
because a page has exactly one `+action.php`, all four intents share one
317-line closure branching on a hidden `intent` field.

This is the real-world data point the 2026-07-02 open question #5 anticipated
("named actions vs. single-controller branching — branching is the
simplicity-bias default until a real site proves it insufficient"). Verdict
so far: branching _worked_ — splitting intents into separate endpoint routes
was considered and rejected, because endpoints would forfeit the fragment
re-render machinery that makes failures swap in place. So multiplexing is the
natural shape, not a workaround. But it produced the largest file in the app,
and nothing documents the idiom.

Candidates: document a dispatch-table pattern (an `intent => callable` map of
named functions in the action file) before reconsidering SvelteKit-style
`?/action` named actions in core. The pattern answer preserves "one page, one
POST surface" and costs nothing; the core answer should wait for a second app
to hit the same wall.

Not planned; recorded so the gap is a decision, not an accident.

## 2026-07-24 — error_log() is the whole operational logging story

Surfaced while building the same client app. It talks to three external
systems and records failures through ten `error_log()` calls, each inventing
its own context format — `"failed for [{$uuid}]"` here, prefix-colon there.
For a content site that is fine and appropriately zero-machinery. For an app
flow, the operational questions arrive quickly ("which submissions failed the
external check this week?") and unstructured strings in the SAPI log can't
answer them.

Candidates: a blessed userland pattern first (one small `Log` helper per
project, documented); a minimal `$app->log()` writing structured lines under
`storage/` only if a second app confirms the need. Monolog-by-default would
be off-brand — but the absence of any seam means every app's observability
starts from zero.

Not planned; recorded so the gap is a decision, not an accident.

## 2026-07-26 — Static asset cache busting is a recurring, forgotten need

> Status: **shipped (2026-11-26).** Built in as the `asset()` Twig function
> ([#13](https://github.com/lemmon/garner-cms-php/issues/13)): a content hash
> in the filename (`main.<hash>.css`), served from the original file by Garner
> when the web server finds no such file. See "Static files in `public/`" in
> `docs/media-handling.md` for why it isn't a copy under `/media/`. The entry
> below is kept as the record of why it was needed.

Surfaced while building a client site, but not new there either: its own
`ROADMAP.md` already had "asset URL cache busting … prefer a Garner helper
when available" written down from an earlier pass, forgotten until it
resurfaced in review. The underlying need — compiled CSS/JS need a versioned
URL so browsers don't serve stale bytes after a redeploy — predates Garner:
every Kirby site the same author built solved this the same way, ad hoc, per
site, because Kirby doesn't ship it by default either.

The workaround this time: a site-level `asset()` Twig helper (`app/twig.php`)
appending `?v=<filemtime>` to `/assets/main.css|js`, plus extending the
`/media/` immutable `Cache-Control` block in `.htaccess` to also cover
`/assets/`. Four lines, no core change.

Adjacent to O3 in `media-handling.md`, but not the same problem: O3 is about
addressing loose, non-page-owned _content_ files (a logo, a shared graphic)
published at request time through `MediaPublisher`. Compiled CSS/JS is
deploy-time build output that already lives inside `public/` and is
referenced on every single page — routing it through the same
publish-on-first-render mechanism would import O1's "cache skips PHP" risk
site-wide instead of scoped to one image. If this becomes a Garner concern,
it's likely its own small mechanism (an `asset()` helper reading a runtime
hash/mtime, or a bundler-emitted manifest for sites that have one), not an
extension of O3.

Not hypothetical, and not a first occurrence: this is at least the second or
third Garner site to need it, and the author expects every public-facing
(non-API) Garner site to need it going forward. Worth weighing against the
"wait for a second site" default this log otherwise uses — the recurrence
evidence already exists, just scattered across per-site ad hoc workarounds
instead of one place.

Not planned; recorded so the gap is a decision, not an accident.

## 2026-07-26 — No way to resolve an arbitrary path or ancestor page from templates

> Status: **partially implemented (2026-08-07).** `Page::parent()` and
> `Page::ancestors()` now cover structural upward traversal. Generic resolution
> of an unrelated route path from templates remains open.

Surfaced while building a case-study subpage on the author's own portfolio
site. The page needed a breadcrumb trail (home / section / current),
including the case where an intermediate path segment (e.g. `/work`) groups
pages but is not itself a page — no `+page.json` there, so it should render
as plain label text instead of a dead link.

`Page` exposes `children()` and `index()` but no `parent()` or `ancestors()`.
`Site` exposes `findById()` for stable-id lookups but nothing to resolve an
arbitrary route path to a `Page` — that capability exists only on
`Pages::find()`, and templates never receive `Pages` itself, only `Page` and
`Site`.

The workaround: a one-line Twig function in `app/twig.php`
(`find_page(path) => $app->pages()->find($path)`, i.e. hand-exposing
`Pages::find()` to templates) plus a hand-rolled Twig macro that splits
`page.path()` into segments, walks each cumulative prefix through
`find_page()`, and falls back to a humanized slug when a segment resolves to
nothing. Four lines in `twig.php`, about thirty in the macro — but every site
that wants breadcrumbs, a "next/previous in section" link, or any other
structural navigation will reinvent this same walk.

Candidates: `Page::parent(): ?Page` and `Page::ancestors(): PageCollection`
(mirroring the existing `children()`/`index()` shape), backed by the
`parent_path` column `ContentIndex` already stores internally but never
surfaces. A generic `Site::find(path): ?Page` (or exposing `Pages` itself to
templates) would additionally cover cases `ancestors()` doesn't, like
resolving a sibling or an unrelated reference path.

The ancestor half is implemented. A generic `Site::find(path)` remains deferred
until a concrete use beyond structural traversal justifies it.

## 2026-07-26 — Drafts have no preview path, not even for the author

> Status: **implemented (2026-08-09).** A page can set `draft_preview` in
> `+page.json`; a request supplying the same value as `?preview=` is served
> the page (with `X-Robots-Tag: noindex`) instead of the public 404. See
> `README.md` ("Draft preview links") and the `page:preview` CLI command. The
> mechanism deliberately stayed simple — a plain, reusable string compared
> with `hash_equals()`, no hashing, no session/cookie exchange — because the
> real requirement turned out to be "keep it out of casual reach and search
> engines," not protecting sensitive data. In scope: a page that is itself
> `draft: true`. Out of scope, as originally written below: a page hidden only
> by cascade from a draft ancestor has no `draft_preview` of its own to check.

Surfaced while building a case-study subpage intentionally not ready to link
or index yet. `draft: true` looked like the right fit, until previewing it
meant editing `+page.json` to `false`, running `reindex`, loading the page,
then reverting and reindexing again to hide it — every time.

The reason: `ContentIndex::dirForPath()` runs
`WHERE path = :path AND draft = 0` unconditionally, and it is the one code
path `Pages::find()` uses to resolve a single page, which is in turn the one
code path `PublicSite::respond()` uses for every request. There is no
bypass — no query param, no session flag, no config toggle — so a draft page
404s for everyone, including whoever wrote it. `children(drafts: true)` and
`index(drafts: true)` exist for listings, but the single-page lookup a real
preview link would need has no equivalent parameter.

This is the concrete case behind the open question already sitting in this
doc's first entry ("How are validation, previews, drafts, approvals, and
publishing handled?"). The answer so far, in practice: don't use `draft` for
anything you need to look at before launch. That's a bigger gap than it
sounds — "write it, preview it, then decide when to make it public" is close
to the default authoring loop for a one-person or agent-assisted site, and
today it's unsupported.

Candidates: a signed preview token or a `?preview=1` query param gated by a
config secret, honored only inside `Pages::find()`'s draft check; or a
`preview: true` request-scoped flag threaded through from a dedicated
`+preview` route or CLI command. Either restores "draft = hidden from the
public, visible to the author" without weakening the public-facing 404.

Not planned; recorded so the gap is a decision, not an accident.

## 2026-08-09 — Comprehensive documentation belongs on Garner's site

The README currently carries installation, concepts, API orientation, and usage
examples because no fuller documentation home exists yet. It is already larger
than the eventual repository front door should be.

The direction is to publish the complete Garner API and concept documentation on
`garnerphp.com`. Until that site is ready, keep necessary guidance in the README
but avoid expanding every implementation detail into a long-form section.
`llms.txt` should remain the short, practical guide for agents building with
Garner. Once the site is complete, the README can be reduced to orientation,
quick start, and links to the canonical documentation.

## 2026-08-09 — Browsing drafts locally still means per-page setup

`children(drafts: true)`/`index(drafts: true)` (see the cascade entry above)
let a template list draft pages, but clicking through any of them still 404s
unless that specific page has `draft_preview` set (README, "Draft preview
links") or a one-time `garner page:preview --open` link is live for it. Both
now exist and cover "hand a link to a client" and "pop one specific page open
for myself," but neither answers the plainer local-dev complaint: browsing an
entire WIP subtree by clicking around a `drafts: true` listing, the way you'd
browse the published site, without touching `+page.json` or minting a token
per page first.

The instinct to reach for `debug` here is understandable but wrong, for a
sharper reason than "it's a different concern": `debug`'s only "default on"
path is `Env::isLocalhost()` (`src/Support/Env.php`), which reads
`SERVER_NAME`/`HTTP_HOST` — both client-supplied. A request claiming
`Host: localhost` against a real, non-loopback deployment would satisfy that
check. Low stakes for `debug` (it only changes error verbosity), but content
visibility is exactly the kind of thing that must never ride on a
request-controllable or environment-inherited signal — `CHANGELOG.md`'s 0.4.1
entry is this project's own precedent: a `.env` without `APP_ENV` set already
once let a config default silently cross from local into a real deploy.

Direction: a config flag in the same family as `app.debug`/`app.url` —
`app.preview.drafts`, read from `APP_PREVIEW_DRAFTS` via `Env::get()` — but
unlike `debug`, defaulting to off with **no host-based fallback at all**.
Explicit opt-in only. When true, the single-page lookup that already backs
`draft_preview` and `--open` (`PublicSite::resolvePreview()`) would treat
every draft as viewable with no token check, still tagged
`X-Robots-Tag: noindex`. That also happens to make an existing
`children(drafts: true)` listing fully clickable for free — the fix for the
single-page gate turns out to be the fix for the listing friction too, no
separate mechanism needed.

`garner serve --preview-drafts` is the proposed ergonomic entry point: a CLI
command that starts the built-in dev server with that flag set for the
process's lifetime. But the flag is the actual mechanism, not the command —
it's already usable today, without `garner serve` existing, as
`APP_PREVIEW_DRAFTS=1 composer start` (composer.json's existing `start`
script just runs `php -S localhost:8040 -t public boot/server.php`; the env
var rides along into that process the same way `APP_DEBUG` already does).
`garner serve` would only add discoverability and a memorable flag over that.

Open questions:

- Does `garner serve` replace `composer start` as the documented way to run
  the dev server, or coexist alongside it? Two ways to start the same server
  risks drift.
- Should `garner serve` pass through port/host/other `php -S` options, or
  stay a thin, opinionated wrapper?
- Exact config key/env var naming — `app.preview.drafts` / `APP_PREVIEW_DRAFTS`
  used above are working names, not settled, though `app.preview.*` is now a
  real namespace (`app.preview.open_ttl` backs `--open`'s token lifetime), so
  nesting this alongside it is likely the right call.

Not planned; recorded so the gap is a decision, not an accident.

## 2026-08-09 — Preview tokens don't survive redirects

Flagged by automated review on the `draft_preview`/`--open` PR: `?preview=`
only ever reaches `PublicSite::resolvePreview()` on the exact request that
carries it. The one place a redirect re-attaches it is the canonical-path
redirect inside `respond()`, which re-appends `$query` verbatim by
construction. A PRG redirect from `respondWithAction()` (`$result->location()`,
the action's own success target) or a controller-returned redirect carries no
such guarantee — neither knows or cares about the preview mechanism, so
`?preview=` is simply absent from the next request. Concretely: submit a form
on a previewed draft page and the success redirect 404s, even though the POST
itself succeeded.

Considered and rejected for now: threading the token through every
redirect-producing path (actions, controllers) so it rides along
automatically. That's real surface area — both are userland-facing contracts
(`ActionResult`, controller returns) that would need to either special-case
"was this request a preview" or have Garner rewrite their `Location` header
after the fact — for a feature whose whole premise is deliberately low-stakes
(see the 2026-07-26 entry above: reused, human-typed phrases are fine,
`hash_equals()` is the only real defense in depth). A cookie- or
session-backed "preview mode" would sidestep the redirect problem entirely,
but that's the same added machinery (session store engagement, a second
credential lifecycle) already weighed and deliberately left out when this
shipped — the token-on-the-URL design was chosen knowing it's a fit for
_reviewing_ an unpublished page, not for exercising interactive flows on one.

Accepted as a known boundary, not a bug: re-appending `?preview=` by hand (or
minting a fresh `--open` link) covers the rare case of needing to keep
navigating a previewed draft after a redirect drops the token.

A related but distinct issue _was_ fixed in the same pass: the canonical-path
redirect (trailing slash) inside `respond()` is the one redirect that
deliberately does carry `?preview=` forward — but `resolvePreview()` was
consuming a `--open` token during the pass that merely decides whether to
redirect, so the token was already spent by the time the redirected request
(the one actually meant to use it) arrived. Fixed by threading whether the
current request is already canonical through to the ephemeral-token check, so
consumption only happens on the request that's actually served.

Not fixed, and not planned: `get()` then `remove()` in that same check isn't
atomic, so two concurrent requests for the same `--open` link (e.g. a
double-click, or a browser prefetch) could both pass the check before either
removes the row, both getting served. `Cache` has no atomic take/consume
primitive to fix this properly, and building one is real new surface for a
race whose worst outcome is the token's own holder seeing the same local page
twice instead of once — no cross-user exposure, no privilege gained. Revisit
only if `Cache` grows an atomic primitive for an unrelated reason.

Not planned; recorded so the gap is a decision, not an accident.

## 2026-11-05 — Trailing slashes stay a single hard-coded form

Question raised while closing the custom-routes gap (issue #9): should a site be
able to choose URLs with a trailing slash (`/about/`) instead of Garner's form
without one (`/about`)? No current site needs it, so the answer for now is no.
This entry records why, and what an option would look like if one ever does.

### Where Garner stands

Every route is canonical without a trailing slash, the root `/` excepted
(`RoutePath::normalize()`). A request that differs from a routable path only by
slashes gets a `308` to the canonical form, with the query string and base path
kept; filesystem pages and, since #9, custom routes behave the same. The
redirect fires only when the canonical path really routes, so a slash variant
of a draft or a missing page is a plain `404`, never a hint. `308` rather than
`301` keeps a `POST /contact/` body intact through the redirect. The rule
lives in PHP, so it is the same under Apache, nginx, Caddy, and `php -S`, with
no server rewrite rules to copy.

### How other tools approach it

A survey from memory, to inform the choice rather than as a reference; check
current documentation before quoting any detail.

- **Serve both, normalize at the web server.** Laravel's router ignores a
  trailing slash and its stock `public/.htaccess` redirects the slashed form
  for non-directories. Rails ignores it too, with an opt-in `trailing_slash`
  for generated URLs. Drupal core paths are slash-less, with redirect
  normalization offered by the contributed Redirect module. Craft's
  `addTrailingSlashesToUrls` shapes the URLs it generates. These keep the
  router simple and leave canonicalization to deployment.
- **One canonical form, the other redirects.** WordPress takes the form from
  the permalink structure (the defaults end in `/`) and `redirect_canonical()`
  enforces it. Django chooses per URL pattern, and `APPEND_SLASH` redirects
  `/about` to `/about/` only when the slashed pattern exists. Symfony treats
  the route definition as canonical and redirects the other spelling for
  `GET`/`HEAD`.
- **A site-wide setting with built-in redirects.** Next.js
  (`trailingSlash: true/false`, `308`), SvelteKit (`'never' | 'always' |
  'ignore'`, settable per route or layout), Astro and Gatsby (the same three
  values). The per-route control in SvelteKit, and the slashed default in
  static generators such as Hugo, follow from static output: a page written as
  `about/index.html` is a directory, and servers add the slash to directories.

Garner already matches the second group and the `'never'` default of the
third: one form, a method-preserving redirect, and (like `APPEND_SLASH`) a
redirect only when its target exists.

### If an option is ever needed

The likely trigger is migrating a site whose existing URLs end in a slash
(WordPress's default permalinks, a static-site export) without breaking inbound
links. The shape that fits Garner:

- A site-wide `app.routing.trailing_slash` with `'never'` (default) and
  `'always'`, named as in Next.js and SvelteKit. No `'ignore'`: serving both
  forms is the duplicate-URL behavior the redirect exists to prevent.
- It changes the public form only. Route identity stays slash-less: index keys,
  `parent_path`, `findById()`, CLI arguments, and `app/routes.php` keys. What
  changes is `page.path`/`page.url` output and the direction of the `308` in
  `PublicSite` and `CustomRoutes`.
- Paths ending in a file name (`/feed.json`, `/sitemap.xml`) never take a
  slash, in both the redirect and the generated URLs.
- Relative links in content resolve differently under `/about/` (`img.jpg`
  becomes `/about/img.jpg`, not `/img.jpg`); the option's documentation has to
  say so.

Not planned; recorded so the single form is a decision, not an accident.
