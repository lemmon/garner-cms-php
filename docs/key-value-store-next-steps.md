# Key-value store — decision record

> Status: **shipped (2026-07-05).** This page keeps the reasoning behind the
> design. The README ("Key-value store") and `llms.txt` describe the API
> (`Application::store()`, `get` / `set` / `add` / `has` / `remove` / `items` /
> `count`, and the `store:*` commands).

## Scope: a key-value store, not a database layer

String keys, JSON values, one SQLite file under `storage/`. The action layer
created the need: a notify-me form has to _keep_ email addresses, and the only
answer was bring-your-own PDO in the action.

The boundary is stated up front because it's where scope creep would start:
the moment this grows `where()` clauses, indexes on JSON fields, or joins, it is
a query builder and needs a different design. A site that outgrows key-value
lookup keeps the escape hatch it always had: its own PDO connection and schema
in `storage/`.

Also out of scope for now: TTL or expiry (nothing in the motivating case
expires), atomic read-modify-write `update($key, callable)` (the per-item key
model removes the motivating need), and multiple named stores.

It's deliberately not the session store. Sessions are per-visitor, expiring
state with their own lifecycle; the store holds durable site data, keyed by
what it is rather than who sent it. The two stay decoupled, though a
SQLite-backed `SessionStore` could later implement the session interface.

## SQLite, in its own file

Per-key JSON files would be more legible to agents, Garner's usual bias, but
the write path decides it. Concurrent form POSTs need atomic insert-if-absent
and safe concurrent writes, meaning file locking Garner would have to get
right. SQLite provides that, is already a hard dependency, and the `sqlite3`
CLI keeps the file from being a black box.

The store is `storage/store.sqlite` (overridable with `app.store.path`), never
`runtime/index.sqlite`: the index is derived and disposable, while the store is
canonical, with nothing to rebuild it from. Back up `storage/`, ignore
`runtime/`. The file and schema are created lazily on first write.

## One key per item

The tempting shape, one key holding a growing array of subscribers, is
rejected. The read-modify-write races against concurrent POSTs (lost updates,
exactly what a spam-exposed form invites), the value grows without bound, and
uniqueness means scanning the array in PHP.

Each item is its own key, namespaced by convention:

```text
email:<hash-of-address>   →  { "email": "…", "created": "…" }
```

Uniqueness becomes structural: `add()` is a single atomic insert-if-absent, and
`false` means "already subscribed", with no check-then-insert window. Key
construction stays in userland: Garner doesn't hash, normalize, or namespace on
the site's behalf.

## JSON values, decoded, without automatic Collections

"JSON-encodable in, decoded value out." Wrapping a scalar in a Collection would
be over-clever and raise round-trip questions. Collections appear only where
they're natural: `items($prefix)` returns one keyed by full key.

Why JSON here when sessions chose `serialize()`: the store's contract is
JSON-shaped _at the boundary_, so an object not round-tripping is a documented
rule, not a silent hazard. And inspectability carries real weight here (the
`store:*` commands, `sqlite3` on a TEXT column) in a way it doesn't for
sessions. Values are encoded with `JSON_PRESERVE_ZERO_FRACTION`, so `2.0` comes
back as a float.

## Naming and placement

- `get` / `set` / `has` / `remove` match `Session` exactly; the two generic
  containers read alike. This doesn't break the no-`get`-prefix rule, which
  bans `getX()` where a noun exists; a generic container has no noun for "the
  thing under this key".
- `Garner\Core\Store`, beside `Session`; a one-class namespace earned nothing.
  The name stands despite `SessionStore`: that's an internal persistence seam,
  while `Store` is the userland container.
- `withStore(Store, callable)` is callback-scoped like `withSession()`, so a
  test can't leak its fake into whatever runs next.
- `created` / `updated` columns are maintained but not exposed by the read API
  until a real consumer motivates the shape.

## Prefixes are plain strings

Prefix matching is literal and case-sensitive, implemented as a `substr()`
equality rather than `LIKE` (SQLite's `LIKE` is ASCII case-insensitive and its
wildcards would need escaping). The `:` separator is a convention, not an API
concept.

A first-class namespace parameter (`get('email', $id)`, a two-column schema)
was considered and rejected:

- It collides with `get(string $key, mixed $default = null)`.
- It forces every key to be two-part, including singletons such as a site
  setting.
- It bakes in exactly two levels, where prefixes give arbitrary depth for free
  (`email:pending:<hash>`).

If prefix ergonomics hurt in practice, the recorded way out is a scoped view,
`$store->space('email')`, with keys prefixed automatically, layered on the
current schema with no migration.

`items()` on a large namespace gets a documented caveat and the `count()`
nudge, not pagination.

## Filesystem hardening

Store values may be personal data (the motivating case is email addresses),
so the file gets the same care as sessions:

- **Owner-only permissions on first write.** The file is chmod'd 0600 on each
  process's first write, not only on creation, so a file pre-created by
  tooling, orphaned by a crash, or first touched by a read heals itself. If
  chmod fails, the write fails: most likely another local user planted the
  file. The one tolerated failure is a file already owner-only, since
  ACL-managed filesystems can fail chmod while the mode is fine. A directory
  Garner creates is 0700.
- **No symlinks.** The store refuses to open its file through a symlink, on
  reads and writes alike, including dangling links. On a world-writable
  directory, another user could otherwise point `store.sqlite` at a path of
  their choosing.
- **Schemaless files read as empty.** Reads check `sqlite_master` first and
  answer "nothing stored" until the table exists, covering the window during
  a concurrent first write.
