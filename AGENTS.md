# AGENTS.md

Guidance for AI agents and contributors working in this repository.

## Site-building agent guidance

See `llms.txt` for short, practical guidance aimed at LLMs building a site or app
with Garner, rather than changing Garner itself.

## Documentation lives in `docs/`

Project notes, design thinking, and brainstorming are kept in `docs/`. These are
working documents: ideas are provisional and may be revised, replaced, or dropped as
Garner develops.

## Writing

Go easy on dashes. Em-dashes (—) are an easy LLM tell when overused. Prefer commas,
periods, colons, or parentheses, and save an em-dash for the rare spot where nothing
else reads right.

## Changelog

End each `CHANGELOG.md` entry that resolves a GitHub issue or pull request with a
link to it on its own line, e.g.
`([#42](https://github.com/lemmon/garner-cms-php/issues/42))`. This applies to the
changelog only, not to GitHub release notes.

## Commit footers

Link each commit to the GitHub issues it works on, with a footer that says
whether it finishes them:

- `Closes #N` when the commit completes the issue, so GitHub closes it on push.
  That includes the last of several commits on one issue.
- `Refs #N` when the commit is one step of several and the issue stays open.
- One commit can do both, e.g. `Closes #46` with `Refs #31` on the next line.

## Names match by exact case

Production is Linux, where `Blog` and `blog` are different names; macOS and Windows
usually treat them as one. Garner follows Linux on every platform, so a mistake shows
up in development and not after a deploy. Routes, `page.file()`, templates and static
files all match by exact case.

- Don't trust `is_file()` or `is_dir()` alone for a name a site author typed. Use
  `Garner\Support\ExactCase`.
- Where it helps, name the right spelling in the error. Don't correct it silently.
- Tests must expect the same result on every filesystem.

## Composer constraints

Dependencies are constrained to major versions only (`^8`). One deliberate
exception: `symfony/http-foundation` requires `^8.1`, because `RenderedResponse`
passes a header bag to the `Response` constructor — an 8.1 signature (8.0 only
accepts an array and would fail with a TypeError). Keep constraints major-only
unless the code genuinely uses a later minor's API; then raise the floor and
note why.

## Be respectful of other people's work

Our brainstorming and design notes often reference other CMSs, projects, and
implementations to explain where Garner's ideas come from and where it makes
different choices. Keep that comparison respectful:

- Credit prior work honestly; many of these projects are mature and well-loved.
- Frame differences as Garner's own trade-offs for its goals, not as flaws in others.
- Describe how another tool works factually; avoid loaded or dismissive language.
- Never disparage another project, vendor, or their community.

This applies to everything in the repository — code comments, commit messages, docs,
and any public-facing text.

## Don't name client projects

Real-world findings recorded in `docs/` (most often `brainstorming.md`) come from
actual sites built on Garner. Many are client work or under NDA, so never write the
exact site name, domain, or client/business name into the repository:

- Describe it by shape instead: "a client site," "a consumer site," "a client app,"
  adding whatever detail actually matters ("a multi-step form flow," "an
  image-heavy site") without naming it.
- Applies everywhere in the repo — docs, code comments, commit messages — the same
  scope as "Be respectful of other people's work" above.
- If the user explicitly names a project and says it's fine to reference (e.g. their
  own public site), that's an exception to make on request, not a default to assume.
