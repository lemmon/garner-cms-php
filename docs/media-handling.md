# Files & media handling

> Status: **first slice implemented** (page-owned files, sidecar metadata, public
> publishing). Several decisions are recorded here as accepted; the open questions
> at the end are deliberately deferred so we can iterate rather than design the whole
> system up front.

This document is a design + decision record, distinct from `brainstorming.md` (which
is an early, fluid idea log).

## What "media" means here

Any non-content file that lives beside a page entry — an image, PDF, video, font,
download — is a **file asset**. Files are owned by the page whose directory they sit
in, exactly like the page's `+page.json` and content files. They are part of the
route tree, version-controlled with the page, and travel with it when it moves.

```text
routes/about/
├── +page.json
├── main.md          → content.main   (parsed content value)
├── team.jpg         → a file asset
└── team.jpg.json    → optional sidecar metadata for team.jpg
```

Garner is a normal mutating PHP application (the "LAMP" model), **not** a static-site
generator. Publishing files, handling form submissions, and other runtime writes are
expected. A build step or static export may come later as an option, but it does not
shape this design.

## Accepted decisions

### 1. Identity is location; no filename-to-id fallback

A page reaches its own files by name: `page.file('team.jpg')`. Within a directory the
filesystem already guarantees unique names, so a file needs **no global id** by
default, and we do **not** invent one from the filename (that would collide constantly
— every page has its own `cover.jpg`).

- **Page-owned** (the common case): `page.file('team.jpg')`, `page.files()`.
- **Cross-page / shared** (opt-in): give a file a stable `id` in its sidecar and
  resolve it from anywhere. Shared assets (a logo, an author avatar, an OG image) take
  this path, or live in a loose container — see open question O3.

### 2. Sidecar metadata, never auto-created

Metadata for `team.jpg` lives in a sibling `team.jpg.json` (or `.yaml`/`.yml`). Unlike
some flat-file CMSs, Garner does **not** create sidecars automatically — they appear
only when an author needs them, keeping directories quiet and legible. A file with no
sidecar simply has empty metadata.

A structured file whose name matches a sibling asset (`team.jpg.json` next to
`team.jpg`) is recognised as that asset's sidecar: it attaches to the file
(`file.meta()` / `file.get('alt')`) and is **not** loaded into the `content.*`
namespace. A standalone `data.json` with no matching sibling is still a normal content
value.

### 3. `url()` publishes; publishing means "public"

Content lives outside the web root (under `routes/`), so it is not directly
downloadable. Calling `file.url()` **publishes** the file into the public media
directory (`public/media/<hash>/<filename>`, gitignored, rebuildable) and returns its
URL. The web server then serves it directly.

Publishing makes a file **publicly downloadable by anyone holding the URL**, forever.
So `url()` is an act of publication, not access control. Truly private or
access-controlled files must **not** be published — they should be streamed through a
controller that performs the access check (see open question O4).

### 4. Content-hashed, immutable URLs

The published path embeds a short content hash (`xxh128`):
`/media/9f3a.../team.jpg`. This makes the URL immutable and cache-bustable — editing
the file changes its hash, so the URL changes and caches refresh on their own. It also
keeps the URL stable when the owning page moves. The hash is computed from the copied
snapshot, not the live source, so the hash in the URL always matches the published
bytes even if the source is edited mid-request — the invariant is that any file at
`/media/<H>/name` holds bytes whose hash is `H`.

### 5. Publish a copied snapshot, not a symlink

Publishing **copies** the bytes into the hash directory (written to a temp file and
atomically renamed). It deliberately does **not** symlink the live source file: a
hash URL addresses specific content, so a symlink would break the immutability of
decision 4 — editing the source would change the bytes served under an unchanged hash
URL (or dangle if the source moves), so already-rendered or cached HTML would no
longer point at content matching its hash. A snapshot keeps `/media/<hash>/file`
serving exactly the bytes that produced its hash. (Symlinking also tripped a second
problem: `symlink()` failing on a host that disallows it emits a warning that the
error handler turns into a 500.) The media directory is always runtime/disposable and
outside version control; the disk cost of copies is paid back by GC — see O2.

### 6. Static files in `public/` are versioned in place, not published

The site's own build output in `public/` (CSS, JavaScript, fonts, icons) is already
public, so it needs a versioned URL, not publishing. `asset('assets/main.css')`
returns `/assets/main.<hash>.css`; no such file exists, so the request falls through
to Garner, which serves the original with an immutable cache header. Only the current
hash, which only `asset()` hands out, is served; an outdated one is redirected,
uncached, to the plain URL. See the README for details.

Copying these files into `/media/` was considered and rejected:

- A copy lives in another directory, so relative references inside it break: a
  stylesheet's `url(../fonts/…)` would need rewriting, and scripts with relative
  imports or a web manifest (whose default scope is its own directory) can't be
  moved at all.
- `/media/<hash>/main.css` alone doesn't say which source it came from, so it
  couldn't be rebuilt on a miss without a hash-to-source index (see O1).
- It duplicates bytes the web server already serves, and adds to O2.

Serving a URL that names no file through PHP is the same fall-through the media
endpoint for O1 and O5 needs, so this is a first use of that pattern, not a separate
mechanism. Resizing stays in the media pipeline: an image that needs derivatives
belongs in `routes/` (or the O3 loose container), not in `public/`.

## What the first slice implements

- `Garner\Content\File` — a file-asset value object: `filename()`, `name()`,
  `extension()`, `path()`, `exists()`, `size()`, `modified()`, `mimeType()`,
  `isImage()`, `width()`, `height()`, `hash()`, `meta()`, `get()`, `alt()`, and
  `url()` (publishes on first call). Dimensions are read from the file's own
  headers by `ImageInfo` (EXIF orientation applied, SVG from its root element),
  never from the sidecar.
- `Garner\Content\FileCollection` — a Laravel collection of files keyed by filename,
  with an `images()` filter.
- `Page::file(string $name): ?File` and `Page::files(): FileCollection` — owner-scoped
  access. Both route through one predicate (`Page::isAssetFile`), so the singular and
  plural accessors expose exactly the same set: regular files inside the page directory
  whose extension is not a content format. Reserved names, paths escaping the directory,
  **symlinks** (which could point outside the tree, e.g. at `/etc/passwd`),
  **server-executable extensions** (`.php` and friends, blocked so publishing cannot
  drop runnable code into `public/`), and parsed content files and their sidecars are
  all excluded — those are reached through `content`, never published as assets.
- Sidecar exclusion (decision 2), via the same `Page::isAssetFile` / `isAssetSidecar`
  predicates used by the accessors — so the content loader **and** `TreeValidator`
  classify directory entries identically (no phantom `garner validate` collisions).
  Sidecar extensions are matched case-insensitively, like every other format.
- `Garner\Content\MediaPublisher` — publishes a file into `public/media/<hash>/` and
  returns its URL; wired through `Application::mediaPublisher()`.

## Open questions

Each is tracked in its own GitHub issue, which holds the options:

- **O1 — Cache that skips PHP.** Implemented: a missing copy is made again
  from its record; see [`media-endpoint.md`](media-endpoint.md).
  [#31](https://github.com/lemmon/garner-cms-php/issues/31)
- **O2 — Garbage collection** of stale published copies. Implemented as
  `media:clean`; see [`media-endpoint.md`](media-endpoint.md).
  [#32](https://github.com/lemmon/garner-cms-php/issues/32)
- **O3 — Loose / site-level assets** that belong to no page.
  [#33](https://github.com/lemmon/garner-cms-php/issues/33)
- **O4 — Private / streamed files** (`RenderedResponse::file()`).
  [#34](https://github.com/lemmon/garner-cms-php/issues/34)
- **O5 — Thumbnails / transforms.** Implemented at render time; O1's endpoint
  remakes missing ones. See [`image-transforms.md`](image-transforms.md).
  [#35](https://github.com/lemmon/garner-cms-php/issues/35)
- **O6 — Conveniences**: computed image dimensions and `file.alt()` shipped;
  `.txt` as an asset remains open.
  [#36](https://github.com/lemmon/garner-cms-php/issues/36)
- **O7 — Defence in depth for the media root**, server- and client-side.
  [#37](https://github.com/lemmon/garner-cms-php/issues/37)
- **O8 — Case-mismatched sidecar basenames** on case-insensitive filesystems.
  [#38](https://github.com/lemmon/garner-cms-php/issues/38)
