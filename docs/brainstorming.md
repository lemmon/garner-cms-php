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

## Findings from real sites

From July 2026 on, this log records gaps found while building real sites on
Garner. Open findings now live in GitHub issues, which hold the full evidence
and candidate designs; each entry below keeps only the date, the gist, and the
link. Entries that were decided rather than deferred keep their reasoning here.

### 2026-07-02 — Endpoints cannot reference each other's URLs

A `/robots.txt` controller hand-composes `$site->url() . '/sitemap.txt'`,
because endpoints are invisible to traversal by design. Implemented on
2026-12-15 as `site.url(path)`, together with the 2026-07-24 query-string
finding. [#17](https://github.com/lemmon/garner-cms-php/issues/17).

### 2026-07-02 — Form submissions / POST handling

Superseded: the action layer shipped on 2026-07-05. See
`docs/form-actions-next-steps.md`. CSRF became the stateless origin check,
flash state became sessions (`docs/sessions-next-steps.md`), and controller
POST branching gave way to a dedicated `+action.php`.

### 2026-07-23 — Image dimensions are hand-maintained in sidecar files

Every image sidecar hardcodes `width`/`height`, and nothing keeps them honest
when the file changes.
[#36](https://github.com/lemmon/garner-cms-php/issues/36).

### 2026-07-23 — Plain-text endpoints are more ceremony than payload

Three `robots.txt`-style endpoints repeat the same header, unused positional
parameters, and join idiom. Implemented on 2026-12-23 as
`RenderedResponse::lines()`. Binding controller parameters by name or type was
left out: it would make the calling contract implicit, and a controller can
already omit trailing parameters and types.
[#18](https://github.com/lemmon/garner-cms-php/issues/18).

### 2026-07-24 — Every app rebuilds the same two test-support classes

A client app's offline HTTP suite rests on an `AppFactory` and a
`BrowserSession` with nothing app-specific in them. Implemented on 2026-12-21 as
`Garner\Testing`. [#15](https://github.com/lemmon/garner-cms-php/issues/15).

### 2026-07-24 — config() returns mixed, so every read is a cast

Implemented on 2026-12-15 as typed readers on `$app->config()`
(`string()`, `int()`, `bool()`, `array()`, `stringList()`).
[#16](https://github.com/lemmon/garner-cms-php/issues/16).

### 2026-07-24 — Absolute URLs with query strings are hand-assembled

An emailed one-time-token link is built by concatenation and
`http_build_query()`. Implemented on 2026-12-15 as `$app->url(path, query)`.
[#17](https://github.com/lemmon/garner-cms-php/issues/17).

### 2026-07-24 — The validator-to-ActionResult handoff repeats verbatim

Implemented on 2026-08-03 as `ActionResult::invalid()`. A narrower friction
from the same form belongs to the `lemmon/validator` roadmap, not Garner's.
Ordinary transformations already return their result (`transform()` feeds
`tryValidate()`'s values). The gap is a `satisfies()` predicate that parses a
value to decide validity, such as a phone number, and can't also return the
parsed result, so the action captured it through a by-reference closure.

### 2026-07-24 — One page, one POST: multi-step flows multiplex intents by hand

A four-intent wizard page shares one 317-line action that branches on a hidden
`intent` field. Branching worked. Endpoint-per-intent was rejected at the time
because it forfeited fragment re-renders. Since then an endpoint with its own
`+template.twig` can return `ActionResult::failure(..., fragment:)` too;
splitting would still lose automatic access to the original page's template.

Documented on 2026-12-04 as a map of `intent => closure` in the one action file
(README, "Several forms on one page";
[#19](https://github.com/lemmon/garner-cms-php/issues/19)). Closures rather than
named functions, because the file is loaded on every dispatch and a second one in
the same process would redeclare them. Named actions in core
(`+action.delete.php`) wait until a second app hits the same wall; how a form
would address one is undecided.

### 2026-07-24 — error_log() is the whole operational logging story

[#20](https://github.com/lemmon/garner-cms-php/issues/20).

### 2026-07-26 — Static asset cache busting is a recurring, forgotten need

Shipped on 2026-11-26 as the `asset()` Twig function
([#13](https://github.com/lemmon/garner-cms-php/issues/13)). Every Garner
site, and every Kirby site the same author built before, had solved it ad hoc.
See "Static files in `public/`" in `docs/media-handling.md` for why it versions
files in place instead of copying them under `/media/`.

### 2026-07-26 — No way to resolve an arbitrary path or ancestor page from templates

The breadcrumb case shipped on 2026-08-07 as `Page::parent()` and
`Page::ancestors()`. Generic path resolution is deferred:
[#21](https://github.com/lemmon/garner-cms-php/issues/21).

### 2026-07-26 — Drafts have no preview path, not even for the author

Implemented on 2026-08-09: a page's `draft_preview` value, supplied as
`?preview=`, serves the draft with `X-Robots-Tag: noindex` (README, "Draft
preview links"; `page:preview` in the CLI). It deliberately stayed simple: a
plain, reusable string compared with `hash_equals()`, with no hashing and no
session or cookie exchange. The real requirement turned out to be "keep it out
of casual reach and search engines", not protecting sensitive data. A page
hidden only by cascade from a draft ancestor doesn't inherit the ancestor's
token, but it can be previewed with a `draft_preview` of its own or a
`page:preview --open` link, without publishing the ancestor.

### 2026-08-09 — Comprehensive documentation belongs on Garner's site

[#23](https://github.com/lemmon/garner-cms-php/issues/23).

### 2026-08-09 — Browsing drafts locally still means per-page setup

Shipped on 2026-12-04 as `app.preview.drafts` and `garner serve
--preview-drafts` ([#22](https://github.com/lemmon/garner-cms-php/issues/22)).
It is an explicit opt-in, never tied to `debug`: that default comes from
`Env::isLocalhost()`, which reads the client-supplied host, so a request claiming
`Host: localhost` could have opened a real deployment's drafts.

### 2026-08-09 — Preview tokens don't survive redirects

`?preview=` reaches `PublicSite::resolvePreview()` only on the request that
carries it. The canonical-path redirect in `respond()` re-appends the query by
construction. An action's PRG redirect or a controller-returned redirect does
not, so submitting a form on a previewed draft lands on a 404 even though the
POST succeeded.

Accepted as a known boundary, not a bug. Threading the token through every
redirect-producing path would touch two userland contracts (`ActionResult`,
controller returns) for a deliberately low-stakes feature. A cookie- or
session-backed preview mode would sidestep it, but that is the machinery left
out when the feature shipped. The token-on-the-URL design fits _reviewing_ an
unpublished page, not exercising interactive flows on one. Re-append
`?preview=` by hand or mint a fresh `--open` link.

Fixed in the same pass: `resolvePreview()` consumed a `--open` token while only
deciding whether to redirect to the canonical path, so the redirected request
found it spent. Consumption now happens only on the request that is served.

Not fixed: the `get()` then `remove()` check isn't atomic, so two concurrent
requests for one `--open` link (a double-click, a browser prefetch) can both be
served. `Cache` has no atomic take primitive, and the worst outcome is the
token's own holder seeing their page twice. Revisit only if `Cache` grows such
a primitive for another reason.

### 2026-11-05 — Trailing slashes stay a single hard-coded form

Question raised while closing the custom-routes gap (issue #9): should a site be
able to choose URLs with a trailing slash (`/about/`) instead of Garner's form
without one (`/about`)? No current site needs it, so the answer for now is no.
This entry records why, and what an option would look like if one ever does.

#### Where Garner stands

Every route is canonical without a trailing slash, the root `/` excepted
(`RoutePath::normalize()`). A request that differs from a routable path only by
slashes gets a `308` to the canonical form, with the query string and base path
kept; filesystem pages and, since #9, custom routes behave the same. The
redirect fires only when the canonical path really routes, so a slash variant
of a draft or a missing page is a plain `404`, never a hint. `308` rather than
`301` keeps a `POST /contact/` body intact through the redirect. The rule
lives in PHP, so it is the same under Apache, nginx, Caddy, and `php -S`, with
no server rewrite rules to copy.

#### How other tools approach it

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

#### If an option is ever needed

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
