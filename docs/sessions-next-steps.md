# Sessions and flash state — decision record

> Status: **shipped (2026-07-05).** This page keeps the reasoning behind the
> design. The README ("Sessions") and `llms.txt` describe the API; out of scope
> remain user accounts and login, token-based CSRF, and non-file session stores
> (the `SessionStore` seam exists for one).

## Scope

Sessions-for-login and sessions-for-flash-messages are different problems
wearing the same name. v1 is a generic per-visitor key/value primitive with
flash built on top, not an auth system. A future login feature would store a
user id in it rather than invent its own storage.

The trigger was the action layer: a Post/Redirect/Get success had no way to
carry a message to the landing page except the URL (`/?subscribed=1`), which
doesn't generalize.

## Garner-owned, not native PHP sessions

`session_start()` + `$_SESSION` would be the least code, but it conflicts with
three things the codebase had already paid for:

- **No superglobals in request-dependent code**, the problem the `Request`
  rewrite eliminated.
- **One response-emission path.** PHP's own session cookie writes bypass
  `RenderedResponse::send()`.
- **Immutable response building.** A side-channel cookie write undermines the
  `with*()` composition.

So `Session` is a Garner facade (`Application::session()` / `withSession()`)
over a pluggable `SessionStore`, configured the same way as
`app.ids.generator`, with a file store under `storage/sessions/` as the only
implementation: no Redis or other new dependency.

## Behavior that carries the design

- **Lazy activation.** No session and no `Set-Cookie` until code changes it:
  `set()`, `flash()`, `regenerate()` or `destroy()` (the last sends an
  expired cookie). Most pages on a flat-file site are anonymous reads, and
  a cookie on every response would quietly break CDN and reverse-proxy caching
  for pages that never needed a session. For a visitor without a session,
  reading is free. One exception applies to a visitor who has one: a request
  that loads pending flash data saves the session and renews the cookie (the
  aging write below), even on a read-only page.
- **The cookie rides `RenderedResponse::withCookie()`**, attached by
  `Application::attachSessionCookie()`, called from both `Router::respond()` and
  `ErrorHandler::emit()`. It was first wired into the router alone; review
  caught that a request that touched the session and then threw would lose its
  writes (a flashed message would resurface). On the error path the call is
  wrapped in a try/catch, so a second failure (say, an unwritable sessions
  directory) can't replace the error page with a blank response.
- **Flash survives exactly one request.** A value flashed now is invisible to
  `consumeFlash()` until the next request, and is never re-persisted from the
  read side. Loading a session that carries flash data marks it dirty, so the
  entry is rewritten without the flash even if nothing else changed: the
  _aging write_. Without it, a read-only PRG landing page would show the
  message on every refresh. It costs no statelessness, since such a request
  already carries a cookie.
- **Garbage collection is explicit** (`garner session:gc`), wired into cron or
  a deploy hook. No per-request probability roll, which would make a random
  request pay for cleanup.
- **Lifetime defaults to 2 hours** (`app.session.lifetime`), matching the
  cookie's own expiry: v1 is for flash and lightweight state, not long logins.
  The cookie's `secure` flag is inferred from `Request::isHttps()` with no
  override, since a wrong override is strictly worse than the inference.

## Security decisions from review

- **Fixation.** An incoming id is used only if `SessionStore::exists()`
  recognizes it as one the store issued; unknown or expired ids are discarded,
  never adopted. `FileSessionStore` also rejects ids that aren't safe filenames
  (path traversal through a tampered cookie).
- **Session ids don't come from `app.ids.generator`.** A project may
  legitimately configure that to something predictable for content ids, and a
  session id is a bearer token. Sessions use `SecureRandomIdGenerator` (128
  bits, not configurable).
- **File permissions.** The directory is created 0700 and files 0600 before
  becoming visible. Originally they used 0755/umask, which on a shared host
  exposed per-visitor state, and the filenames alone leak the bearer tokens.
- **Atomic writes.** Write to a temp file, then `rename()`. `LOCK_EX` only
  protected against concurrent writers; the lockless read path could see a
  half-written file, treat a live session as absent, and `gc()` would sweep
  it. `gc()` also clears orphaned temp files after a one-minute grace period.
- **Expected races don't escalate.** Garner's error handler promotes warnings
  to exceptions, so legitimate concurrency warnings are muted: a file vanishing
  between `is_file()` and the read, two first writes racing `mkdir()`,
  `unlink()` of an already-removed file. A non-scalar cookie
  (`garner_session[]=x`) reads as absent instead of throwing.
- **`_flash` is reserved.** Pending flashes nest under it, so `set('_flash',
…)` throws rather than silently losing the value.

## Serialization: `serialize()`, not JSON

Reversed from the original lean. Garner's legibility bias is for content meant
for human editing, and nobody edits a session file. JSON has round-trip
hazards for values stored blindly: a whole-number float can lose its type
(depending on `serialize_precision`), and `json_decode(..., true)` turns
objects into arrays. `unserialize()` reads back with `allowed_classes: false`,
so a tampered file can't become an object-injection gadget chain; an object
survives as an incomplete-class stub rather than degrading to an array.

The key-value store made the opposite choice for its own reasons; see
`docs/key-value-store-next-steps.md`.
