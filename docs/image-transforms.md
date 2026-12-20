# Image transforms

> Status: **implemented.** All five steps are done: the recipe
> (`Garner\Content\ImageTransform`), the GD engine that renders it
> (`GdImageEngine`), `url`, `srcset()` and `sources()` through
> `MediaPublisher`, and the user docs (README's "Resized and converted images"
> and "Responsive images", and `llms.txt`). Step 5, the endpoint (#31) and
> cleanup (#32), is in [`media-endpoint.md`](media-endpoint.md). It picks up
> open question O5 from
> [`media-handling.md`](media-handling.md)
> ([#35](https://github.com/lemmon/garner-cms-php/issues/35)). The decisions
> below are settled; the API sketch is still open to change while building.
> The core decision was revised once records and the endpoint existed: copies
> are now made on first request by default (see "Revised: made on first
> request").

Resized and re-encoded copies of page-owned images: a 800px WebP of a 6000px
JPEG, a square crop for a card, a `srcset` for a hero. Long overdue: every
image-heavy site so far either ships originals or resizes by hand before
committing.

## The core decision: generate at render time

The transform issue assumed derivatives would be made by a media endpoint on
first request (#31), which then needs a gate so `?w=9999` can't be used to burn
CPU and disk. Both candidate gates (a persisted job file, a signed URL) are real
work, and the endpoint itself is blocked on a URL scheme that can find its
source without an index.

This proposal sidesteps both for v1: **a derivative is generated when a
template asks for its URL**, exactly the way `file.url()` already publishes an
original (decision 3 in `media-handling.md`).

```twig
<img src="{{ photo.resize(800).format('webp').url }}">
```

- **No gate needed.** Only sizes a template names are ever made. The URL is a
  path to a file on disk, not a parameter anyone can change.
- **No endpoint needed.** The web server serves `public/media/…` directly, as
  it does for originals today.
- **It fits what exists.** Publishing is already lazy, already writes into
  `public/media/`, already handles the concurrent-first-request race.

Costs, accepted for v1:

- **The first render of an image-heavy page is slow,** since it makes every
  derivative it names. Later renders find the files and skip the work. One
  request starts no new derivative once it has spent 10 seconds resizing
  (half of `max_execution_time` when that is lower); the rest are served as
  originals (or left out of a `srcset`) and made by later requests. It's a
  threshold, not a ceiling: one very large image can still run past it. A warm-up command could take that cost off visitors (open question Q6).
- **A page cache that skips PHP still misses files** (#31). That is true of
  originals today, so transforms don't make it worse. When #31 lands, the
  endpoint can rebuild derivatives too; see "Path to the endpoint".

Prior art takes different routes for different goals: static generators such as
Hugo process images at build time; Kirby writes a small job file at render time
and generates the thumbnail when its URL is first requested; Glide-based
systems such as Statamic generate from URL parameters, optionally signed.
Render-time generation is the closest fit for Garner today because it reuses the
publishing path it already has, and it leaves the job-file route open (below).

## Revised: made on first request

Agreed on 2026-12-20
([#46](https://github.com/lemmon/garner-cms-php/issues/46)). Rendering every
derivative before the HTML ships turned out to be the cost that mattered: on an
image-heavy site in local development, every changed image or recipe meant a
slow page. Once step 5 gave every copy a record and an endpoint that makes a
recorded copy on request, the job-file approach costs nothing extra, so it is
now the default (`app.media.generate: 'request'`):

- `url`, `srcset()` and `sources()` record a missing derivative and return its
  URL without rendering. The browser's request misses on disk, the endpoint
  makes the file and serves it immutable, and the web server serves it from
  then on. The record is still the gate: only recipes a render named are made.
- `'render'` keeps the behaviour above, render budget included, for hosts
  where missing files under `/media/` can't reach PHP. Recipes that can't be
  recorded (a file outside `routes/`, a records file that can't be written)
  are also made at render time, since the endpoint couldn't make them.
- Originals are still published at render time: that's a file copy.
- A derivative that can't be made from an unchanged source falls back to the
  original, as at render time: the endpoint publishes it and answers with an
  uncached `302`. In debug mode the endpoint throws instead (a 500), so the
  broken image is visible. A `srcset` can no longer leave out a width that
  fails; its request redirects to the original.
- With one `php -S` worker, `garner serve` makes images one request at a time,
  but the page is already shown, and lazy images are only made when they come
  into view. More workers are
  [#47](https://github.com/lemmon/garner-cms-php/issues/47); making every
  image ahead of time is
  [#48](https://github.com/lemmon/garner-cms-php/issues/48).

For reference, Kirby makes a missing thumbnail the same way, and on a failure
lets the error through (keeping the job, so each request tries again) rather
than serving the original. Garner keeps its render-time choice of serving the
original, and keeps the error visible in debug mode instead.

## API sketch

Transforms hang off `File` and return an immutable value, so a chain never
changes the file it started from:

```twig
{% set hero = page.file('hero.jpg') %}

{# Fit within 800px wide, keep aspect ratio, never upscale. #}
{{ hero.resize(800).url }}

{# Fit within a box. #}
{{ hero.resize(800, 600).url }}

{# Fill the box exactly, cropping the overflow. #}
{{ hero.crop(400, 400).url }}

{# Re-encode. #}
{{ hero.resize(800).format('webp').quality(75).url }}

{# Dimensions of the result, for <img width height>. #}
<img src="{{ hero.resize(800).url }}"
     width="{{ hero.resize(800).width }}" height="{{ hero.resize(800).height }}">

{# srcset helper: widths larger than the source become the source's own width. #}
<img src="{{ hero.resize(800).url }}"
     srcset="{{ hero.format('webp').srcset([400, 800, 1600]) }}"
     sizes="(min-width: 60rem) 50vw, 100vw">
```

- `resize(width, height = null)`: fit inside the box, keep the aspect ratio.
- `crop(width, height)`: cover the box, crop what overflows. Centred, or
  around the sidecar's focal point (see below).
- `ratio(width, height)`: crop to an aspect ratio at the largest size the
  source allows, without resizing. The usual starting point for a `srcset` of
  a crop.
- `format(name)`: `jpg`, `png`, `webp`, `avif`, `gif`. Defaults to the source
  format.
- `quality(int)`: per call; otherwise a per-format default from config
  (`app.media.quality.webp`, …). PNG and GIF are lossless and ignore it.
- `width()` / `height()`: computed from the source dimensions (#36's
  `ImageInfo`) and the recipe, **without** generating the file, so a template
  can ask for dimensions cheaply.
- `url()`: generates the derivative if it doesn't exist yet, then returns its
  URL.
- **Never upscale, never distort.** `resize(2000)` on a 1200px source gives
  1200px. `crop(1600, 900)` on a 1200 × 1200 source gives 1200 × 675: the
  requested shape at the largest size that fits. Asking for more pixels than
  exist only makes a bigger file.

### Crops at several widths

A card often needs a 16:9 crop of a 4:3 photo, then that crop at several
widths. Two rules make this one chain instead of a separate API:

- **Every transform is a recipe, and every recipe has the same methods.**
  `File` is the empty recipe. `url`, `width`, `height`, `srcset()` and
  `sources()` work on any of them, so `srcset()` on a crop gives that crop at
  each width, keeping its shape.
- **A chain collapses into one operation.** However the template chains it,
  the recipe resolves to a rectangle in the source, an output size, a format
  and a quality. The image is resampled once, from the original, never from an
  earlier derivative. `hero.crop(1600, 900).resize(800)` and
  `hero.crop(800, 450)` name the same file.

```twig
{% set card = page.file('hero.jpg').ratio(16, 9) %}
{% set widths = [400, 800, 1200] %}
<img src="{{ card.resize(800).url }}" srcset="{{ card.srcset(widths) }}"
     sizes="(min-width: 60rem) 33vw, 100vw"
     width="{{ card.width }}" height="{{ card.height }}" alt="{{ card.alt }}">
```

Widths larger than the crop allows are dropped, as for the original, and the
crop's full width takes their place.

**Art direction** (a different crop per breakpoint) is the same thing with
`<source media>`, one recipe per crop:

```twig
{% set hero = page.file('hero.jpg') %}
<picture>
  {% for source in hero.ratio(1, 1).sources([400, 800], ['avif', 'webp']) %}
    <source media="(max-width: 40rem)" type="{{ source.type }}" srcset="{{ source.srcset }}">
  {% endfor %}
  {% for source in hero.ratio(21, 9).sources([1200, 2400], ['avif', 'webp']) %}
    <source type="{{ source.type }}" srcset="{{ source.srcset }}">
  {% endfor %}
  <img src="{{ hero.ratio(21, 9).resize(1200).url }}" alt="{{ hero.alt }}"
       width="{{ hero.ratio(21, 9).width }}" height="{{ hero.ratio(21, 9).height }}">
</picture>
```

**Focal point, in v1.** Centred crops are fine for one ratio, but cropping the
same photo to 1:1, 16:9 and 21:9 is where a centred crop cuts off a face. The
sidecar can name the point to keep in frame, as fractions of the width and
height:

```json
{ "alt": "The team", "focus": [0.3, 0.4] }
```

Every crop centres on that point as far as the source edges allow. It's a few
lines in the crop maths, so it ships with crops rather than after them.

The value object is `Garner\Content\ImageTransform`; `file.transform()` gives
the empty recipe, and `File`'s `resize`, `crop`, `ratio`, `format` and
`quality` start a chain from it.

## URLs and files

```text
public/media/<key>/hero-800w.webp
public/media/<key>/hero-400x400c.jpg
```

- `<key>` hashes the **recipe**: source content hash, normalised parameters,
  and a pipeline version. The readable suffix (`-800w`, `-400x400c`) is for
  people reading HTML and logs; the key alone identifies the file.
- This differs from originals, where the hash is of the published bytes
  (decision 4). Encoder output isn't stable across GD versions, so hashing the
  output would change URLs on a PHP upgrade with no content change. The
  invariant for derivatives becomes: a file at `/media/<key>/…` was made from
  the source bytes and recipe that `<key>` names. The engine reads the source
  again, so it checks the source still has the size the recipe was measured
  on, and the publisher hashes it again after rendering; a source replaced
  mid-request is dropped rather than published under a key that names other
  bytes. (A source swapped and swapped back during one render would slip
  through; rendering from a copied snapshot would close that, at the cost of
  a copy per derivative.)
- **The pipeline version** goes into the key so a fix to the resizer (better
  sharpening, an orientation fix) produces new URLs instead of
  serving stale derivatives forever under immutable cache headers.
- Writes go to a temp file and are renamed into place, as `MediaPublisher`
  already does, so a request never sees half a file and two racing requests
  produce the same result.
- Because the key comes from the source's content hash, editing the image
  changes every derivative URL. Old derivatives become garbage for #32.

## Engine: GD first

GD ships with almost every PHP install and, on current builds, reads and
writes WebP and AVIF. Imagick and libvips are better at the edges (colour
profiles, very large images, speed) but are often missing on shared hosts.

- A small internal interface (load, orient, resize, crop, encode) with a GD
  implementation. Imagick can be added behind it later without changing the
  template API.
- No new dependency: the operations Garner needs are few, and GD's own
  functions cover them.

What GD means in practice:

- **EXIF orientation is ours to apply.** GD ignores it, so the pipeline reads
  it with `ImageInfo::orientation()` (#36) and rotates or flips before
  resizing.
- **AVIF rotation isn't read yet.** An AVIF can carry its own quarter-turn
  property (`irot`), which browsers apply. `ImageInfo` reads only JPEG's EXIF
  orientation, so a rotated AVIF reports its stored dimensions, and GD won't
  apply the rotation when decoding either. Rare in uploaded images; worth
  handling if the engine work turns up a real case, since it needs a small
  ISOBMFF box reader.
- **Metadata is stripped.** EXIF (GPS included) and XMP are dropped from
  derivatives. That's a privacy win, and worth stating in the docs.
- **Colour profiles are dropped.** Most web images are sRGB, where this changes
  nothing. Wide-gamut photos (Display P3, straight off a phone) can shift
  slightly. Converting to sRGB properly needs Imagick; v1 accepts the shift and
  documents it.
- **Memory.** GD decodes the whole image: a 6000 × 4000 photo needs about 96 MB.
  The engine estimates that from the dimensions before decoding. When it's more
  than `memory_limit` allows, it raises the limit for the request if the host
  lets it (as WordPress does for image work), and otherwise fails with a clear
  message instead of a fatal out-of-memory error. PHP's bundled GD counts pixel
  memory against `memory_limit`; a system libgd (Homebrew, some distributions)
  allocates outside it, where the raise is harmless.
- **GIF output** keeps one fully transparent colour: GD drops alpha when it
  reduces colours, so the engine maps every mostly transparent pixel to a
  reserved palette entry itself.
- **Known gaps, left until a real image needs them:** a truecolor PNG that
  marks transparency with a single colour key (`tRNS`) instead of an alpha
  channel comes out opaque, and a still GIF whose one frame is smaller than
  its canvas loses the frame's offset. Editors rarely write either.
- **Sharpening** is a light 3 × 3 unsharp kernel after a reduction to 75% or
  less, only for opaque results (a JPEG source or JPEG output): GD convolves
  colour but not alpha, which would darken the edges of transparent areas.

## What doesn't get transformed

- **SVG** is already resolution-independent. A transform of an SVG keeps the
  original file and only scales the reported `width()` / `height()`, upscaling
  included. `crop()` fits the whole drawing in the box rather than cropping it,
  and `ratio()`, `format()` and `quality()` change nothing, so templates don't
  need to branch on the format.
- **Animated images** (GIF, WebP, APNG, AVIF sequences): GD keeps only the
  first frame, so they pass through untouched, like SVG, except that their
  reported size is never scaled up. `ImageInfo::isAnimated()` walks the
  file's blocks by their lengths (GIF frames, PNG chunks, the AVIF brand
  list) without decoding anything.
- **Images in `public/`** stay outside the pipeline (decision 6). An image that
  needs derivatives belongs in `routes/`, or in the site-level container from
  #33 once it exists.

## Path to the endpoint

When #31 adds a media endpoint, it can rebuild derivatives as well as
originals, without opening the `?w=9999` hole: each render-time `url()` call
records its recipe, and the endpoint only builds recipes it finds recorded.
That is the "persisted job file" gate from #35, arrived at from working code
instead of designed up front. Built in step 5, with the records in
`storage/media.sqlite`; see [`media-endpoint.md`](media-endpoint.md).

## Decisions

Agreed on 2026-12-16, except Q7, which is still a proposal.

- **Q1 — Unsupported format: fall back.** A site asking for `avif` on a host
  whose GD can't write it gets WebP, then the source format, and the fallback
  is logged. A broken deploy is worse than a slightly larger file. A
  `garner doctor`-style check reports which formats the host supports.
- **Q2 — Default qualities:** JPEG 82, WebP 80, AVIF 60, overridable per
  format in config. To be checked against real photos while building the
  engine.
- **Q3 — Sharpening: yes,** a light unsharp pass after a large downscale,
  where GD's resampling visibly softens the result.
- **Q4 — `srcset` takes widths only** in v1. Named presets in config can come
  later if templates start repeating the same lists.
- **Q5 — No configured upper bound.** Never upscaling already caps every
  request at the source size.
- **Q6 — Warm-up: later.** Not part of v1. Revisit once the first-render cost
  shows up on a real site, or with static export.
- **Q7 — `<picture>`: return data, not markup (proposal).**

### Q7: what a helper should own

The `<picture>` markup belongs to the template: `class`, `loading`,
`decoding`, `fetchpriority`, `sizes`, `alt`, and art-direction `media` queries
are all page decisions. A helper that writes the markup either grows an
options bag for every one of them or gets bypassed the first time a template
needs something it doesn't offer.

What a template can't get right on its own is the set of facts behind the
markup:

- **Which formats this host can write.** With Q1's fallback, a hand-written
  `<source type="image/avif">` on a host without AVIF would point at WebP
  files while announcing AVIF, duplicating the WebP source. A helper drops
  formats the host can't produce.
- **The same widths in every source,** with widths larger than the source
  image dropped consistently, so the AVIF and WebP `srcset` match.
- **The right MIME type** for each source.

So the helper returns one entry per format, best first, and the template
writes the markup:

```twig
{% set hero = page.file('hero.jpg') %}
{% set widths = [400, 800, 1600] %}
<picture>
  {% for source in hero.sources(widths, ['avif', 'webp']) %}
    <source type="{{ source.type }}" srcset="{{ source.srcset }}" sizes="100vw">
  {% endfor %}
  <img src="{{ hero.resize(800).url }}" srcset="{{ hero.srcset(widths) }}" sizes="100vw"
       width="{{ hero.width }}" height="{{ hero.height }}" alt="{{ hero.alt }}"
       loading="lazy">
</picture>
```

- `sources(widths, formats)` returns entries with `type` and `srcset`. A
  format the host can't write, or that matches the source format (already
  covered by the `<img>`), is left out instead of falling back.
- For SVG and animated images it returns no entries, so the same template
  prints a plain `<img>` of the original.
- A ready-made `picture()` Twig function could come later, built on
  `sources()`, if the same markup keeps being written. Starting from the data
  keeps that optional instead of making it the only way in.

## Proposed order of work

1. `ImageTransform` value with `resize`, `crop`, `ratio`, `format`,
   `quality`, the focal point, a chain collapsing into one source rectangle and
   output size, computed `width()` / `height()`, and the URL scheme. No pixels
   yet.
2. ~~GD engine: decode, orient, resize, crop, encode; memory estimate; animated
   and SVG passthrough.~~ Done. All eight EXIF orientations checked against
   Chrome.
3. ~~Wire `url()` through the publisher with atomic writes; `srcset()` and
   `sources()` helpers; Q1 fallback and the supported-formats check.~~ Done.
   A derivative that can't be made is logged and the original served (thrown
   in debug mode). A `srcset` or `<source>` leaves it out instead, since the
   original would claim a width or type it doesn't have. Each failure is
   logged once per request and reason, so a host without GD logs one line,
   not one per image. A failed crop serves the uncropped original while its
   `width` and `height` still describe the crop, so crop images want a box of
   the crop's shape (`aspect-ratio`) and `object-fit: cover`, together, to keep
   their shape when that happens. `garner validate` lists the writable formats.
4. ~~Docs, `llms.txt`, and a recipe for responsive images.~~ Done, in the
   README and `llms.txt`.
5. ~~Then #31 (endpoint plus recorded recipes) and #32 (garbage collection),
   which derivatives make more pressing.~~ Done; see
   [`media-endpoint.md`](media-endpoint.md).
