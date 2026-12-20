# Media endpoint and cleanup

> Status: **implemented.** Step 5 of [`image-transforms.md`](image-transforms.md):
> a media endpoint so published files resolve without a render
> ([#31](https://github.com/lemmon/garner-cms-php/issues/31)), and cleanup of
> stale copies ([#32](https://github.com/lemmon/garner-cms-php/issues/32)).
> `MediaRecords`, `MediaEndpoint`, `MediaCleaner` and `media:clean`. The
> decisions below were agreed on 2026-12-19. Since
> [#46](https://github.com/lemmon/garner-cms-php/issues/46) the endpoint is
> also where derivatives are normally made: a render records them and the
> endpoint makes each on its first request (see
> [`image-transforms.md`](image-transforms.md), "Revised: made on first
> request").

## The problem

Everything in `public/media/` is made when a template asks for its URL. That
holds as long as the HTML and the files come from the same render on the same
disk. Three ordinary setups break it:

- **A page cache or CDN** serves HTML without running PHP. The HTML is fine; it
  was rendered once. But if the files it links are later missing, nothing makes
  them again until that page renders.
- **A new release directory** (a symlinked deploy) starts with an empty
  `public/media/`, while cached HTML from the last release still links the old
  copies.
- **Several servers** behind a load balancer: one renders the page and makes
  the copies, another gets the image request.

And `public/media/` only grows: a replaced photo leaves its old copies behind,
along with every width a template stopped asking for.

## The core decision: record what was published

When a copy is made, Garner records how to make it again: the source's path
relative to `routes/`, its content hash, and for a derivative the resolved
recipe (source rectangle, output size, format, quality). A request for a
missing `/media/<key>/<filename>` falls through to Garner, which looks the key
up and makes the copy from its record.

- **The record is the gate.** Only a key some render actually produced can be
  rebuilt, so the endpoint can't be used to make arbitrary sizes (`?w=9999`),
  and it never publishes a file no template called `url()` on. This is the
  "persisted job file" gate from #35, arrived at from working code.
- **It needs no secret.** The alternative, a self-describing URL signed with a
  site key, would need Garner's first `APP_SECRET`, a URL that spells out the
  recipe, and the source's route path in every media URL, which breaks decision
  4 of `media-handling.md` (the URL survives the page moving).
- **Cleanup needs the same records.** A derivative's key can't be traced back
  to its source without them, so #32 gets them for free.

Prior art: Kirby writes a job file per thumbnail at render time and makes the
image on its first request, which is the same gate with the work moved to the
endpoint. Garner keeps making copies during the render (so a site without a
page cache behaves exactly as today) and uses the record only for misses.

### Where records live

One SQLite file, `storage/media.sqlite` (table: key, filename, source,
source hash, recipe as JSON, created). Not `runtime/`, which is per release,
and not `public/media/`, which is the thing being rebuilt. `storage/` is
already the directory a deploy shares across releases and servers, for the
key-value store and sessions, so a record written by one release or server is
there for the next.

A record is written when its copy is made, once, not on every `url()` call, so
a render with nothing new to make does no extra work.

## The endpoint

A `GET` or `HEAD` for `/media/<32 hex>/<filename>` that the web server couldn't
serve from disk reaches Garner's front controller, as versioned `asset()` URLs
already do. Garner handles it before custom routes and pages:

1. No record for the key, or a filename that doesn't match it: not a media
   request; it falls through to the usual 404.
2. The source is still at its recorded path, still a page asset, and still has
   the recorded hash: make the copy (publish or render), write it into
   `public/media/` as a render would, and serve it with the one-year immutable
   cache header. Later requests are served by the web server directly.
3. A derivative that can't be made from an unchanged source (another pipeline
   version, a format the host no longer writes, a failed render): the original
   is published, if its bytes still hash to the recorded source hash, and
   answered with an uncached `302`, the way a render falls back to it. In debug
   mode a failed render throws (a 500). Revised in #46: this used to redirect
   only to an original a render had already published, so a crop that couldn't
   be remade never published the uncropped original.
4. The source changed: an uncached `302` to the source's current original if a
   render has already published that, here or on a server sharing the records,
   otherwise `404`. A source that is gone: `404`. The endpoint never publishes
   bytes no render asked for: replacing a public file with a private one
   doesn't expose it. A recorded original is copied again only if its bytes
   still hash to its key.

A copy can have several records, one per source path: the same file in two
pages, or a page that moved. A render that finds a copy already made records
its source if that path is new (one indexed read per URL otherwise), so a
moved file's copies stay live and rebuildable. The endpoint tries each
record in turn.

One copy per request, so the render budget doesn't apply.

The nginx snippet in the README (`location ^~ /media/ { … }`) serves only files
that exist; it needs `try_files $uri /index.php$is_args$args;` so misses reach
Garner. Apache's usual front-controller rewrite already does this.

## Cleanup: `media:clean`

A command in the `cache:clear` / `session:gc` family, safe to run on a cron or
after a deploy:

- Removes copies whose source is gone or has changed. Their records are
  marked stale and kept for 30 days: each server has its own `public/media/`,
  so other servers' runs still need them to find their copies stale, and the
  endpoint still needs them to redirect old URLs from cached HTML. A source
  that changes back clears the mark. A source this user can't read counts as
  current.
- Removes `.tmp` files left by a render that died, once they are an hour old.
- Keeps copies that have no record (made before records existed, or whose
  record couldn't be written) unless `--unrecorded` is passed: the endpoint
  can't make them again, so HTML a page cache still holds would lose them for
  good. With the flag they go once they are an hour old, since a render records
  a copy just after making it.
- A file it can't remove is listed, and the command exits nonzero.
- `--dry-run` lists what it would remove; the default prints counts and the
  bytes freed.
- `--all` removes every copy and record, for a full reset. That is only safe
  when no HTML is cached outside PHP.

What it can't see is a copy whose source is unchanged but which no template
asks for any more (a width dropped from a `srcset`). Telling those apart needs
a record of use on every request, which costs more than the disk it saves.
They stay until the source changes, or until `--all`.

It is not part of `reindex`, which runs on every deploy and, in scan mode, on
requests. Checking records means hashing every recorded source.

## Consequences

- **Unpublishing takes a change.** The endpoint brings a copy back from its
  record, so removing a `url()` call from a template doesn't unpublish a file
  while it is unchanged. Changing, moving or deleting the file and running
  `media:clean` does. (Before, the copy also stayed in `public/media/` until
  someone cleared it; now clearing it isn't enough.)
- **Copies made before this release have no record.** They are served as
  before, and a render that uses one records it. `media:clean --unrecorded`
  removes the rest once cached pages have been refreshed.
- **Several servers must share `storage/`,** as they already must for sessions
  and the store, or a server without the record answers `404`.

## Decisions

Agreed on 2026-12-19, as proposed:

- **Q1 — Records:** SQLite in `storage/`, not JSON files or signed URLs.
- **Q2 — A stale request:** an uncached `302` to the current original; a
  source that is gone is a `404`. Refined in review: the endpoint redirects
  only to an original a render has already published, for a changed source and
  for a copy that can't be made alike. Revised in #46: for a copy that can't be
  made from an unchanged source, the endpoint publishes the original itself.
- **Q3 — Cleanup:** a standalone `media:clean`, not part of `reindex`.
- **Q4 — Unrecorded copies:** `media:clean` removes them. Revised in review:
  they stay unless `--unrecorded` is passed, because cached HTML may still
  link a copy the endpoint can't make again.

A recorded derivative is rebuilt from its resolved recipe at its recorded
output size, and the endpoint checks that the rebuilt recipe gives the
requested key and filename. That also catches a pipeline version bump and a
host that can no longer write the recorded format; both redirect to the
original. `media:clean` treats a recipe of another pipeline version as stale.
