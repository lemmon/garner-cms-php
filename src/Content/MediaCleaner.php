<?php

declare(strict_types=1);

namespace Garner\Content;

use Garner\Core\MutesWarnings;
use Throwable;

/**
 * Removes stale copies from `public/media/` for `media:clean`: copies whose
 * source is gone or has changed, or whose recipe is of a previous pipeline
 * version, and temporary files a render left behind when it died. A stale
 * record is marked, not removed, and goes after RETENTION: other servers
 * sharing it still find their copies stale, and the endpoint can still
 * redirect an old URL to the current original.
 *
 * Copies with no record (made before records existed, or whose record couldn't
 * be written) are kept unless asked: the endpoint can't make them again, so
 * HTML a page cache still holds would lose them for good.
 *
 * A copy whose source is unchanged stays, even when no template asks for it
 * any more: telling those apart would need a record of every request.
 */
final class MediaCleaner
{
    use MutesWarnings;

    /**
     * Seconds before a temporary file counts as left behind, and an unrecorded
     * copy as orphaned: a render writes its record just after the copy, so a
     * newer one may simply not be recorded yet.
     */
    private const GRACE = 3600;

    /**
     * Seconds a stale record is kept after its copy is first removed: other
     * servers sharing the records still need it to find their own copies
     * stale, and the endpoint to redirect old URLs that cached HTML still
     * links.
     */
    private const RETENTION = 30 * 86_400;

    /**
     * Each source's current hash, null when it is gone, or false when it
     * can't be read, by recorded path, for one pass: one source usually has
     * many records (every width and format).
     *
     * @var array<string, string|false|null>
     */
    private array $hashes = [];

    public function __construct(
        private readonly string $mediaRoot,
        private readonly MediaRecords $records,
    ) {}

    /**
     * @param bool $all Remove every copy and record, current or not.
     * @param bool $dryRun Report what would go without removing anything.
     * @param bool $unrecorded Also remove copies with no record, once they are
     *     older than GRACE.
     * @return array{files: list<string>, bytes: int, records: int, failed: list<string>}
     *     The removed paths relative to the media root, their size, the number
     *     of records removed (stale for longer than RETENTION), and the paths
     *     that couldn't be removed.
     */
    public function clean(bool $all = false, bool $dryRun = false, bool $unrecorded = false): array
    {
        $this->hashes = [];
        $recorded = [];
        $live = [];
        $stale = [];
        $revived = [];

        foreach ($this->records->all() as $record) {
            $copy = $record['key'] . '/' . $record['filename'];
            $recorded[$copy] = true;
            $id = [$record['key'], $record['filename'], $record['source'], $record['stale_since']];

            if ($all || !$this->isCurrent($record)) {
                $stale[] = $id;

                continue;
            }

            $live[$copy] = true;

            if ($record['stale_since'] !== null) {
                $revived[] = $id;
            }
        }

        $files = [];
        $failed = [];
        $bytes = 0;

        foreach ($this->entries() as $relative => $path) {
            if (
                array_key_exists($relative, $live)
                || !$all && !$this->isRemovable($relative, $path, $recorded, $unrecorded)
            ) {
                continue;
            }

            $size = (int) $this->muted(static fn(): int|false => filesize($path));

            if (!$dryRun && !$this->delete($path)) {
                $failed[] = $relative;

                continue;
            }

            $files[] = $relative;
            $bytes += $size;
        }

        return [
            'files' => $files,
            'bytes' => $bytes,
            'records' => $this->updateRecords($all, $dryRun, $stale, $revived, $failed),
            'failed' => $failed,
        ];
    }

    /**
     * Remove the stale records due to go (every one for `--all`, otherwise
     * those stale for longer than RETENTION) and mark the newly stale ones.
     * Records of copies that couldn't be removed stay, so a retry still finds
     * the copy stale.
     *
     * @param list<array{string, string, string, int|null}> $stale
     * @param list<array{string, string, string, int|null}> $revived
     * @param list<string> $failed
     * @return int The number of records removed, or that would be.
     */
    private function updateRecords(
        bool $all,
        bool $dryRun,
        array $stale,
        array $revived,
        array $failed,
    ): int {
        if ($all && $failed === []) {
            if (!$dryRun) {
                $this->records->clear();
            }

            return count($stale);
        }

        $failed = array_flip($failed);
        $cutoff = time() - self::RETENTION;
        $remove = [];
        $mark = [];

        foreach ($stale as [$key, $filename, $source, $since]) {
            if (
                !array_key_exists($key . '/' . $filename, $failed)
                && ($all || $since !== null && $since < $cutoff)
            ) {
                $remove[] = [$key, $filename, $source];

                continue;
            }

            if ($since === null) {
                $mark[] = [$key, $filename, $source];
            }
        }

        if ($dryRun) {
            return count($remove);
        }

        foreach ($remove as [$key, $filename, $source]) {
            $this->records->remove($key, $filename, $source);
        }

        foreach ($mark as [$key, $filename, $source]) {
            $this->records->markStale($key, $filename, $source, time());
        }

        // A source that changed back (a reverted edit) makes its record current again.
        foreach ($revived as [$key, $filename, $source]) {
            $this->records->markStale($key, $filename, $source, null);
        }

        return count($remove);
    }

    /**
     * Whether $path is gone afterwards, removed here or by a concurrent run.
     */
    private function delete(string $path): bool
    {
        if (!$this->muted(static fn(): bool => unlink($path)) && file_exists($path)) {
            return false;
        }

        $this->removeEmptyDirectory(dirname($path));

        return true;
    }

    /**
     * Whether an entry that isn't live may go: a stale copy or a left-behind
     * temporary file always, a copy with no record only when asked and older
     * than GRACE (a render records a copy just after making it).
     *
     * @param array<string, true> $recorded
     */
    private function isRemovable(
        string $relative,
        string $path,
        array $recorded,
        bool $unrecorded,
    ): bool {
        if (array_key_exists($relative, $recorded) || str_starts_with($relative, '.')) {
            return true;
        }

        return $unrecorded && !$this->isRecent($path);
    }

    private function isRecent(string $path): bool
    {
        $modified = $this->muted(static fn(): int|false => filemtime($path));

        return $modified !== false && $modified >= (time() - self::GRACE);
    }

    /**
     * Whether a record still describes its source: the file is still a page
     * asset with the recorded hash, and a derivative's recipe is of this
     * pipeline version. A source that can't be read counts as current.
     *
     * @param array{source: string, source_hash: string, recipe: array<string, mixed>|null} $record
     */
    private function isCurrent(array $record): bool
    {
        if (
            $record['recipe'] !== null
            && ($record['recipe']['version'] ?? null) !== ImageTransform::PIPELINE_VERSION
        ) {
            return false;
        }

        if (!array_key_exists($record['source'], $this->hashes)) {
            try {
                $source = $this->records->source($record['source']);
                $this->hashes[$record['source']] = $source === null
                    ? null
                    : $this->muted($source->hash(...));
            } catch (Throwable) {
                // Unreadable here (permissions for the user running the
                // command): unknown, so kept rather than removed.
                $this->hashes[$record['source']] = false;
            }
        }

        $hash = $this->hashes[$record['source']];

        return $hash === false || $hash === $record['source_hash'];
    }

    /**
     * Copies (`<key>/<filename>`) and left-behind temporary files in the media
     * root, by path relative to it. Anything else there is left alone.
     *
     * @return array<string, string>
     */
    private function entries(): array
    {
        $entries = [];

        foreach ($this->list($this->mediaRoot) as $name) {
            $path = $this->mediaRoot . '/' . $name;

            if (preg_match(MediaPublisher::TEMP_PATTERN, $name) === 1) {
                if (!$this->isRecent($path)) {
                    $entries[$name] = $path;
                }

                continue;
            }

            if (
                preg_match('/^' . MediaPublisher::KEY_PATTERN . '$/D', $name) !== 1
                || !is_dir($path)
                || is_link($path)
            ) {
                continue;
            }

            foreach ($this->list($path) as $filename) {
                if (!is_file($path . '/' . $filename)) {
                    continue;
                }

                $entries[$name . '/' . $filename] = $path . '/' . $filename;
            }
        }

        return $entries;
    }

    private function removeEmptyDirectory(string $directory): void
    {
        if ($directory !== $this->mediaRoot && $this->list($directory) === ['.', '..']) {
            $this->muted(static fn(): bool => rmdir($directory));
        }
    }

    /**
     * @return list<string>
     */
    private function list(string $directory): array
    {
        $names = $this->muted(static fn(): array|false => scandir($directory));

        return $names === false ? [] : $names;
    }
}
