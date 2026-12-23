# CLI expansion — decision record

> Status: **partly shipped; the rest is tracked in GitHub issues.** This page
> keeps the bar new commands must clear and the commands deliberately left out.
> Candidate designs and their open questions live in the linked issues.

## The bar

`docs/brainstorming.md` sets it: direct file edits stay a first-class workflow,
so a command must earn its place by preventing boilerplate, mistakes, or
inconsistent project state, not by wrapping something a person or agent can
already do safely with a text editor. New commands are designed against the
"CLI requirements for agents" checklist there (non-interactive, structured
output, a dry run where effects are broad, stable exit codes). It's a design
checklist, not a flag contract: each command supports only the options its
`--help` lists. `store:count`, for example, deliberately prints a bare integer
with no `--json`, and `cache:clear` has no `--dry-run`. The checklist stays in
one place so the two documents don't drift.

## Shipped from this proposal

- `page:list`, `page:show`, `page:draft`, `page:publish`
- `store:add`, `store:count`
- `id:generate`

Added later, outside this proposal: `serve`
([#39](https://github.com/lemmon/garner-cms-php/issues/39)) and its
`--preview-drafts` option
([#22](https://github.com/lemmon/garner-cms-php/issues/22)).

`page:move` ([#25](https://github.com/lemmon/garner-cms-php/issues/25)) shipped on
2026-12-23 and settled the questions it shares with `page:copy` and `page:delete`:
they take routes, not ids, and rebuild the index inline. It records no redirect,
because core has no redirect facility.

Notes on how they behave are in the README, `llms.txt`, and `CHANGELOG.md`. One
decision worth keeping here: `page:draft` and `page:publish` rebuild the index
inline and synchronously. The original reason, a `dir:mtime`-only fingerprint
that couldn't tell two same-second edits apart, is historical:
`ContentIndex::fingerprint()` now includes the `draft` field, so `scan` mode
sees the toggle. The inline rebuild still matters in `locked` mode, where
requests never rescan.

## Tracked in issues

- The remaining page mutations:
  [#24](https://github.com/lemmon/garner-cms-php/issues/24)
  - `page:copy` — [#26](https://github.com/lemmon/garner-cms-php/issues/26)
  - `page:delete` — [#27](https://github.com/lemmon/garner-cms-php/issues/27)
- `store:export` / `store:import` —
  [#28](https://github.com/lemmon/garner-cms-php/issues/28)
- Removing store keys by prefix —
  [#29](https://github.com/lemmon/garner-cms-php/issues/29)
- `media:clean` — [#32](https://github.com/lemmon/garner-cms-php/issues/32)

## Considered and left out

- **A timestamp command** alongside `id:generate`. Ids earn a command because
  the format is a per-project choice (`app.ids.generator`) an agent can't see
  from outside. Timestamps don't: `llms.txt` only asks `created` to be a
  non-empty timestamp string, and no `app.timezone` or canonical format
  exists to get wrong. Revisit if a canonical format is ever adopted.
- **Session inspection** (`session:list` or similar). Session files are keyed
  by bearer-token ids and hold per-visitor state; a browsing command normalizes
  exactly what the 0600/0700 hardening exists to discourage. `session:gc` stays
  the only session command.
- **A generic metadata setter** (`page:set <route> <field> <value>`). A
  freeform setter is a worse editor than an editor; `draft` is the only
  core-owned boolean, and it got its own pair of commands.
- **Interactive modes or wizards.** Flags only.
- **Queries into store values** (`store:find --where …`). The key-value
  boundary from `docs/key-value-store-next-steps.md` applies to the CLI too.
- **Redirect management.** It depends on a redirect facility core doesn't have.
