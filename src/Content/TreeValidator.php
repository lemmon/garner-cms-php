<?php

declare(strict_types=1);

namespace Garner\Content;

use Garner\Support\ExactCase;
use RuntimeException;

/**
 * Read-only integrity check for the content tree. Unlike ContentIndex (which
 * builds the route index and throws on the first problem), this walks every page
 * and collects all issues, for `garner validate` / CI / agents.
 */
final class TreeValidator
{
    public function __construct(
        private readonly string $contentPath,
        private readonly ?string $templatesPath = null,
        private readonly ?string $controllersPath = null,
    ) {}

    /**
     * @return list<ValidationIssue>
     */
    public function validate(): array
    {
        $issues = [];
        $seenIds = [];

        if (is_dir($this->contentPath)) {
            $this->walk($this->contentPath, $issues, $seenIds);
        }

        return $issues;
    }

    /**
     * @param list<ValidationIssue>   $issues
     * @param array<string, string>   $seenIds
     */
    private function walk(string $dir, array &$issues, array &$seenIds): void
    {
        $entry = null;

        try {
            $entry = EntryFile::find($dir);
        } catch (RuntimeException $exception) {
            $issues[] = new ValidationIssue($this->relative($dir), $exception->getMessage());
        }

        if ($entry !== null) {
            $this->checkEntry($dir, $entry, $issues, $seenIds);
        }

        if ($entry === null && EntryFile::hasEndpointFiles($dir)) {
            $this->checkEndpoint($dir, $issues, $seenIds);
        }

        $names = scandir($dir);

        if ($names === false) {
            return;
        }

        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $child = $dir . '/' . $name;

            if (is_dir($child)) {
                $this->walk($child, $issues, $seenIds);

                continue;
            }

            $this->checkReservedName($dir, $name, $issues);
        }
    }

    /**
     * Garner's own files, like +page.json, are lowercase. In another case macOS
     * and Windows still find them, but Linux doesn't, and the page or its
     * controller is gone after a deploy.
     *
     * @param list<ValidationIssue> $issues
     */
    private function checkReservedName(string $dir, string $name, array &$issues): void
    {
        $expected = strtolower($name);

        if ($name === $expected || !str_starts_with($name, '+')) {
            return;
        }

        $reserved = [
            ...EntryFile::CANDIDATES,
            EntryFile::CONTROLLER,
            EntryFile::ACTION,
            PageLoader::TEMPLATE_FILE,
            // Read only at the top of the tree.
            ...($dir === $this->contentPath ? SiteLoader::CANDIDATES : []),
        ];

        if (!in_array($expected, $reserved, true)) {
            return;
        }

        $issues[] = new ValidationIssue(
            $this->relative($dir . '/' . $name),
            sprintf('File must be named "%s"; Linux doesn\'t find it in another case', $expected),
        );
    }

    /**
     * @param list<ValidationIssue> $issues
     * @param array<string, string> $seenIds
     */
    private function checkEntry(string $dir, string $entry, array &$issues, array &$seenIds): void
    {
        try {
            $meta = FormatParser::parse($entry);
        } catch (RuntimeException $exception) {
            $issues[] = new ValidationIssue($this->relative($entry), $exception->getMessage());

            return;
        }

        if (!is_array($meta)) {
            $issues[] = new ValidationIssue(
                $this->relative($entry),
                'Entry must decode to an object',
            );

            return;
        }

        try {
            PageMeta::assertValid($meta, $this->relative($entry));
        } catch (InvalidEntryException $exception) {
            $issues[] = new ValidationIssue($this->relative($entry), $exception->getMessage());
        }

        $id = PageMeta::resolveId($meta, $dir, root: $dir === $this->contentPath);
        $relative = $this->relative($entry);

        if (array_key_exists($id, $seenIds)) {
            $issues[] = new ValidationIssue($relative, sprintf(
                'Duplicate page id "%s" (already used by "%s")',
                $id,
                $seenIds[$id],
            ));
        }

        $seenIds[$id] ??= $relative;

        $this->checkTemplateCase($dir, $entry, PageMeta::template($meta), $issues);
        $this->checkContentCollisions($dir, $entry, $issues);
    }

    /**
     * The `template` field names a shared template and a controller. A name that
     * differs from its file only by case doesn't find it; one with no file at
     * all is allowed. Co-located files win over the field.
     *
     * @param list<ValidationIssue> $issues
     */
    private function checkTemplateCase(
        string $dir,
        string $entry,
        ?string $template,
        array &$issues,
    ): void {
        if ($template === null) {
            return;
        }

        if (EntryFile::siblingFile($dir, PageLoader::TEMPLATE_FILE) === null) {
            $this->checkCase($entry, $template, $this->templatesPath, '.twig', $issues);
        }

        if (EntryFile::controllerFile($dir) === null) {
            $this->checkCase($entry, $template, $this->controllersPath, '.php', $issues);
        }
    }

    /**
     * @param list<ValidationIssue> $issues
     */
    private function checkCase(
        string $entry,
        string $template,
        ?string $path,
        string $extension,
        array &$issues,
    ): void {
        if ($path === null) {
            return;
        }

        $file = $template . $extension;
        $spelling = ExactCase::spelling($path, $file);

        if ($spelling === null || ExactCase::matches($path, $file)) {
            return;
        }

        $issues[] = new ValidationIssue(
            $this->relative($entry),
            sprintf('Template "%s" doesn\'t match the case of its file "%s"', $template, $spelling),
        );
    }

    /**
     * A directory with a +controller.php and/or +action.php but no entry file is a
     * route endpoint (the latter alone makes it a POST-only action-only endpoint):
     * it carries no metadata, but its id (the directory name, or PageMeta::ROOT_ID
     * at the root) shares the global id
     * namespace, so duplicates are reported here just as ContentIndex enforces them.
     *
     * @param list<ValidationIssue> $issues
     * @param array<string, string> $seenIds
     */
    private function checkEndpoint(string $dir, array &$issues, array &$seenIds): void
    {
        $id = PageMeta::resolveId([], $dir, root: $dir === $this->contentPath);
        $relative = $this->relative($dir);

        if (array_key_exists($id, $seenIds)) {
            $issues[] = new ValidationIssue($relative, sprintf(
                'Duplicate page id "%s" (already used by "%s")',
                $id,
                $seenIds[$id],
            ));
        }

        $seenIds[$id] ??= $relative;
    }

    /**
     * @param list<ValidationIssue> $issues
     */
    private function checkContentCollisions(string $dir, string $entryPath, array &$issues): void
    {
        $names = scandir($dir);

        if ($names === false) {
            return;
        }

        $seen = [];

        foreach ($names as $name) {
            if (str_starts_with($name, '.') || str_starts_with($name, '+')) {
                continue;
            }

            $path = $dir . '/' . $name;

            if (!is_file($path) || $path === $entryPath) {
                continue;
            }

            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

            if (!FormatParser::supportsContent($extension)) {
                continue;
            }

            // Mirror the content loader: a structured file beside an asset is that
            // asset's sidecar, not content, so it never collides.
            if (Page::isAssetSidecar($dir, $name)) {
                continue;
            }

            $key = pathinfo($name, PATHINFO_FILENAME);

            if (array_key_exists($key, $seen)) {
                $issues[] = new ValidationIssue(
                    $this->relative($dir),
                    sprintf('Content name collision for "%s"', $key),
                );

                continue;
            }

            $seen[$key] = true;
        }
    }

    private function relative(string $path): string
    {
        $relative = ltrim(substr($path, strlen($this->contentPath)), '/');

        return $relative === '' ? '.' : $relative;
    }
}
