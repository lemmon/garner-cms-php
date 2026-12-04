# Form actions and HTTP handling — decision record

> Status: **shipped (2026-07-05; method rule tightened 2026-08-20).** The action
> layer was built and then exercised on a real notify-me email-capture form.
> This page keeps the reasoning behind it; the README ("Form actions",
> "Action-only endpoints") and `llms.txt` describe the shipped behavior, and
> `CHANGELOG.md` has the history. Several forms on one page share its
> action through a documented map of handlers; named actions in core wait for a
> second app that needs them
> ([#19](https://github.com/lemmon/garner-cms-php/issues/19)).

## Why a separate action file

Before this, a POST worked by branching on the request method inside
`+controller.php`. Fine for a small contact form, but for a multi-step flow one
controller ends up owning two concerns: loading read-side page state for
rendering, and handling write-side mutations and their side effects. That was
the scaling concern.

```text
routes/register/+page.json
routes/register/+template.twig
routes/register/+controller.php   # read side: render context (GET/HEAD)
routes/register/+action.php       # write side: the route's POST
```

`+action.php` is named for consistency with `+controller.php`. The action
signature is the controller contract with the request prepended,
`(Request, Page, Site, Application)`, rather than a SvelteKit-style event
object. SvelteKit's event and `fail()` exist for JavaScript destructuring and
for serializing results across a network boundary; server-rendered PHP needs
less, and one contract shape across the codebase reads better.

## One method rule, no exceptions (2026-08-20)

GET/HEAD belongs to the controller (and/or template), POST belongs exclusively
to `+action.php` when one exists, and every other verb is `405 Method Not
Allowed` with an `Allow` header, on pages and endpoints alike. A controller is
a GET pre-processor, never a router.

The first version kept backward compatibility: without an action, a POST still
ran the controllers, and a returned `RenderedResponse` answered it; endpoints
kept full method freedom. That was dropped on purpose in favor of one
opinionated rule with no special cases by route shape.

## HTTP substrate: HttpFoundation behind a Garner facade

`symfony/http-foundation` supplies the request and response primitives
(method, headers, bags, cookies, uploads, raw body, testable request creation).
It does not bring Symfony Routing or HttpKernel: the filesystem route tree is
the product.

Exactly one request object exists in userland: a Garner `Request` facade,
instance-based, replacing the old static `Core\Request` rather than living
beside it. Two request objects with different capabilities was the failure
mode to avoid. HttpFoundation isn't exposed directly because its `getMethod()`
/ `getContent()` naming collides with the house bare-accessor rule, and the
testability benefit only appears once Garner itself stops reading
superglobals. `RenderedResponse` stays Garner-owned, with immutable
`withHeader()` / `withCookie()` and one emission path.

## CSRF: origin checking, shipped with the action layer

An action layer without default protection would be insecure by default, so
CSRF could not wait for sessions. The idea that fits a stateless flat-file
system is the one SvelteKit also uses: reject a form POST whose browser-declared
origin isn't the site's own. Garner's own version (`Core\OriginCheck`,
`app.csrf.check_origin`) works like this:

- **Scope:** only POSTs with a form content type
  (`application/x-www-form-urlencoded`, `multipart/form-data`, `text/plain`),
  the three a cross-site HTML form can send without a CORS preflight. A JSON
  POST is outside it, even with an `Origin` header.
- **Header precedence:** `Sec-Fetch-Site` is consulted first, since browsers
  compute it themselves and it doesn't depend on the scheme PHP sees behind a
  proxy; `Origin` is the fallback for browsers that don't send it. With
  `Sec-Fetch-Site` present, only `same-origin` or `none` pass, so an `http`
  page posting to the `https` site is still rejected: the browser's own scheme
  switch counts, TLS termination doesn't.

Deliberate softenings of strict origin equality, which held up on the real
form:

- A form POST with _neither_ header passes (curl, webhook deliveries: no
  browser, no ambient credentials). Rejection requires positive cross-site
  evidence.
- An `https` origin is accepted against an `http` base on the same host, so
  TLS-terminating proxies that hide the protocol don't 403 legitimate
  same-origin forms.

The check deliberately lets non-browser spam through. Garner has no built-in
defence against it: the prototype form added its own honest honeypot (visibly
labeled, `display: none`; its action answers it with the normal success
redirect and stores nothing), and a new form gets that only if its author
adds one.

## Results: `ActionResult`

The prototype decided `ActionResult` earns its place, because each constructor
carries a default a bare `RenderedResponse` gets wrong inside an action:

- `failure(array $data, int $status = 422)` re-renders the page with the data
  as `form`. `invalid()` packages `lemmon/validator`'s errors and values
  without coupling the dispatcher to the validator.
- `redirect(string $location, int $status = 303)` for Post/Redirect/Get.
  (`RenderedResponse::redirect()` defaults to method-preserving 308, which is
  right for canonical redirects and wrong after a POST.)

`success()` stayed out: success without navigation is the htmx-fragment case,
served by a `RenderedResponse`.

Two rules around the failure re-render:

- **`form` is always defined**, `null` on plain GET, and not overridable from
  controller data, so templates never depend on lax `strict_variables`.
- **The re-render is the GET render plus `form`.** Controllers see the request
  as a true GET (`Request::asGet()`): no form fields, files, body, or
  Content-Type. A method-branching controller can't hijack the re-render or
  starve it of context, and nothing built from `form()` / `json()` / `body()`
  reacts to the already-handled submission.

## htmx: fragments from the same template

htmx needs no separate routing model. The partial API is Twig named-block
rendering of the _same_ page template (`renderPageFragment()`), the
established htmx "template fragments" pattern, with no new file type.

The motivating gotcha: htmx ignores `4xx` responses by default, so a full-page
422 re-render was a silent no-op for an htmx form. `ActionResult::failure(...,
fragment: 'block')` answers an htmx POST failure with just that block, keeping
the honest 422; the site opts htmx into swapping it with the `htmx-config` meta
tag. Success navigation is covered by `ActionResult::redirect()` translating to
`HX-Redirect`.

Trade-off: a block rendered alone doesn't run `{% set %}` statements outside
it, so fragment blocks must be self-contained. A template that can't comply
skips the fragment and uses client-side `hx-select` against the full
re-render.
