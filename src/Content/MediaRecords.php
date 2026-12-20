<?php

declare(strict_types=1);

namespace Garner\Content;

use Garner\Core\HardensSqliteFile;
use PDO;

/**
 * How each copy in `public/media/` was made, so it can be made again: the
 * source's path relative to `routes/`, the source's content hash, and for a
 * derivative its resolved recipe. Written when a copy is made, read by the
 * media endpoint when a copy is missing (a page cache served HTML without a
 * render, a new release, another server) and by `media:clean` to find stale
 * copies. Only a copy some render produced has a record, so the endpoint never
 * makes a size or publishes a file no template asked for.
 *
 * One SQLite file under `storage/` (not `runtime/`, which is per release, and
 * not `public/media/`, which is what gets rebuilt), created on first write.
 */
final class MediaRecords
{
    use HardensSqliteFile;

    private ?PDO $pdo = null;

    private bool $schemaReady = false;

    private bool $hardened = false;

    public function __construct(
        private readonly string $path,
        private readonly string $routesPath,
    ) {}

    /**
     * Record how the copy at `<key>/<filename>` was made from $source. One copy
     * can have several sources (the same file in two pages, or a page that
     * moved), each its own record; the copy stays live while any of them is
     * current. A source outside `routes/` (a file built by hand, as tests do)
     * has no route-relative path, so it isn't recorded.
     *
     * @param array<string, mixed>|null $recipe A derivative's recipe; null for an original.
     * @param string $sourceHash The hash of the bytes the copy was made from.
     */
    public function record(
        string $key,
        string $filename,
        File $source,
        ?array $recipe,
        string $sourceHash,
    ): void {
        $relative = $this->relativePath($source->path());

        if ($relative === null) {
            return;
        }

        $this
            ->writer()
            ->prepare(
                'INSERT INTO media (key, filename, source, source_hash, recipe, created)'
                . ' VALUES (:key, :filename, :source, :hash, :recipe, :now)'
                . ' ON CONFLICT (key, filename, source) DO UPDATE SET'
                . ' source_hash = excluded.source_hash, recipe = excluded.recipe, stale_since = NULL',
            )
            ->execute([
                ':key' => $key,
                ':filename' => $filename,
                ':source' => $relative,
                ':hash' => $sourceHash,
                ':recipe' => $recipe === null ? null : json_encode($recipe, JSON_THROW_ON_ERROR),
                ':now' => gmdate('c'),
            ]);
    }

    /**
     * Whether a copy of $source can be recorded, and so made again by the
     * media endpoint: only a page asset under `routes/`, which the endpoint
     * finds again from its recorded path.
     */
    public function canRecord(File $source): bool
    {
        $relative = $this->relativePath($source->path());

        return $relative !== null && $this->source($relative) !== null;
    }

    /**
     * Whether `<key>/<filename>` is recorded for $source (or $source has no
     * route-relative path to record), so a render that finds the copy already
     * made writes a record only for a new source.
     */
    public function has(string $key, string $filename, File $source): bool
    {
        $relative = $this->relativePath($source->path());

        if ($relative === null) {
            return true;
        }

        $pdo = $this->reader();

        if ($pdo === null) {
            return false;
        }

        $statement = $pdo->prepare(
            'SELECT 1 FROM media WHERE key = :key AND filename = :filename AND source = :source',
        );
        $statement->execute([':key' => $key, ':filename' => $filename, ':source' => $relative]);

        return $statement->fetch() !== false;
    }

    /**
     * The records for one copy, one per source; none when no render made it.
     *
     * @return list<array{key: string, filename: string, source: string, source_hash: string, recipe: array<string, mixed>|null, stale_since: int|null}>
     */
    public function find(string $key, string $filename): array
    {
        $pdo = $this->reader();

        if ($pdo === null) {
            return [];
        }

        $statement = $pdo->prepare(
            'SELECT * FROM media WHERE key = :key AND filename = :filename ORDER BY source',
        );
        $statement->execute([':key' => $key, ':filename' => $filename]);
        $rows = [];

        while (is_array($row = $statement->fetch())) {
            $rows[] = self::row($row);
        }

        return $rows;
    }

    /**
     * Every record, read in batches so a large site's records needn't fit in
     * memory, and so no read stays open (holding off publishers' writes) while
     * the caller works on a batch, e.g. hashing sources.
     *
     * @return iterable<array{key: string, filename: string, source: string, source_hash: string, recipe: array<string, mixed>|null, stale_since: int|null}>
     */
    public function all(): iterable
    {
        $pdo = $this->reader();

        if ($pdo === null) {
            return;
        }

        $statement = $pdo->prepare(
            'SELECT * FROM media WHERE (key, filename, source) > (:key, :filename, :source)'
            . ' ORDER BY key, filename, source LIMIT 500',
        );
        $after = ['', '', ''];

        do {
            $statement->execute([
                ':key' => $after[0],
                ':filename' => $after[1],
                ':source' => $after[2],
            ]);
            $batch = $statement->fetchAll();
            $statement->closeCursor();

            foreach ($batch as $row) {
                $record = self::row($row);
                $after = [$record['key'], $record['filename'], $record['source']];

                yield $record;
            }
        } while (count($batch) === 500);
    }

    public function remove(string $key, string $filename, string $source): void
    {
        if ($this->reader() === null) {
            return;
        }

        $this
            ->writer()
            ->prepare(
                'DELETE FROM media WHERE key = :key AND filename = :filename AND source = :source',
            )
            ->execute([
                ':key' => $key,
                ':filename' => $filename,
                ':source' => $source,
            ]);
    }

    /**
     * Mark a record stale since $since (a Unix time), or current again with
     * null. A stale record stays for a while after its copies are removed, so
     * other servers' `media:clean` still finds their copies stale and the
     * endpoint can still redirect old URLs to the current original.
     */
    public function markStale(string $key, string $filename, string $source, ?int $since): void
    {
        $this
            ->writer()
            ->prepare(
                'UPDATE media SET stale_since = :since'
                . ' WHERE key = :key AND filename = :filename AND source = :source',
            )
            ->execute([
                ':since' => $since,
                ':key' => $key,
                ':filename' => $filename,
                ':source' => $source,
            ]);
    }

    public function clear(): void
    {
        if ($this->reader() === null) {
            return;
        }

        $this->writer()->exec('DELETE FROM media');
    }

    /**
     * The recorded source as a page asset, or null when it is gone or no
     * longer a publishable asset (renamed to a content format, replaced by a
     * symlink, moved outside `routes/`).
     */
    public function source(string $relative, ?MediaPublisher $publisher = null): ?File
    {
        $segments = explode('/', $relative);

        // Route directories may start with a dot (`.well-known`), but nothing
        // may climb out; the file itself is named as Page names assets.
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }

        if (!Page::isSafeAssetName($segments[count($segments) - 1])) {
            return null;
        }

        $path = $this->routesPath . '/' . $relative;

        return Page::isAssetFile($path) ? new File($path, $publisher) : null;
    }

    /**
     * Records hold a connection, which can't be serialized; a publisher cached
     * with a page reconnects on its next write.
     *
     * @return array{path: string, routesPath: string}
     */
    public function __serialize(): array
    {
        return ['path' => $this->path, 'routesPath' => $this->routesPath];
    }

    /**
     * @param array{path: string, routesPath: string} $data
     */
    public function __unserialize(array $data): void
    {
        $this->path = $data['path'];
        $this->routesPath = $data['routesPath'];
    }

    private function relativePath(string $path): ?string
    {
        $root = rtrim($this->routesPath, '/') . '/';

        if (str_starts_with($path, $root)) {
            return self::normalize(substr($path, strlen($root)));
        }

        $real = realpath($path);
        $realRoot = realpath($this->routesPath);

        if ($real === false || $realRoot === false || !str_starts_with($real, $realRoot . '/')) {
            return null;
        }

        return self::normalize(substr($real, strlen($realRoot) + 1));
    }

    /**
     * Without empty segments: a configured `routes/` path makes page paths
     * like `routes//about/hero.jpg`.
     */
    private static function normalize(string $relative): ?string
    {
        $segments = array_filter(
            explode('/', $relative),
            static fn(string $segment): bool => $segment !== '',
        );

        return $segments === [] ? null : implode('/', $segments);
    }

    /**
     * @param array<mixed> $row
     * @return array{key: string, filename: string, source: string, source_hash: string, recipe: array<string, mixed>|null, stale_since: int|null}
     */
    private static function row(array $row): array
    {
        $recipe = is_string($row['recipe'] ?? null) ? json_decode($row['recipe'], true) : null;

        return [
            'key' => (string) $row['key'],
            'filename' => (string) $row['filename'],
            'source' => (string) $row['source'],
            'source_hash' => (string) $row['source_hash'],
            'recipe' => is_array($recipe) ? $recipe : null,
            'stale_since' => is_numeric($row['stale_since'] ?? null)
                ? (int) $row['stale_since']
                : null,
        ];
    }

    private function reader(): ?PDO
    {
        if ($this->pdo === null) {
            if (!is_file($this->path) && !is_link($this->path)) {
                return null;
            }

            $this->pdo = $this->connectSqlite($this->path, 'Media records');
        }

        // Records decide what the endpoint publishes and what cleaning
        // removes, so a file another local user could write is refused before
        // it is read, as Cache does.
        $this->harden();

        if (!$this->schemaReady) {
            $statement = $this->pdo->query(
                "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'media'",
            );

            if ($statement === false || $statement->fetch() === false) {
                return null;
            }

            $this->schemaReady = true;
        }

        return $this->pdo;
    }

    private function harden(): void
    {
        if ($this->hardened) {
            return;
        }

        $this->hardenFile($this->path, 'media records', 'refusing to use it');
        $this->hardened = true;
    }

    private function writer(): PDO
    {
        if ($this->pdo === null) {
            $this->ensureFileDirectory($this->path, 'storage directory');
            $this->pdo = $this->connectSqlite($this->path, 'Media records');
        }

        $this->harden();

        if (!$this->schemaReady) {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS media ('
                . 'key TEXT NOT NULL, filename TEXT NOT NULL, source TEXT NOT NULL,'
                . ' source_hash TEXT NOT NULL, recipe TEXT, created TEXT NOT NULL, stale_since INTEGER,'
                . ' PRIMARY KEY (key, filename, source))',
            );
            $this->schemaReady = true;
        }

        return $this->pdo;
    }
}
