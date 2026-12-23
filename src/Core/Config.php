<?php

declare(strict_types=1);

namespace Garner\Core;

use UnexpectedValueException;

/**
 * Read access to the merged configuration (`config/*.php`, one top-level key
 * per file) by dot path, e.g. `mail.dsn` for `config/mail.php`'s `dsn`.
 *
 * get() returns the raw value. The typed readers return the value as that
 * type, so a call site needs no cast, and fail with the key named when it has
 * another shape. A missing key, or one set to null, falls back to $default;
 * without a default it fails too. Values are not converted: an env string
 * such as "3600" is not an int, so cast it in the config file.
 */
final class Config
{
    /**
     * @param array<string, mixed> $values
     */
    public function __construct(
        private readonly array $values = [],
    ) {}

    /**
     * Every value, one top-level key per config file.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->values;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->values;

        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }

            $value = $value[$segment];
        }

        return $value;
    }

    public function string(string $key, ?string $default = null): string
    {
        $value = $this->get($key) ?? $default ?? throw self::missing($key, 'a string');

        return is_string($value)
            ? $value
            : throw self::wrongType($key, 'a string', get_debug_type($value));
    }

    public function int(string $key, ?int $default = null): int
    {
        $value = $this->get($key) ?? $default ?? throw self::missing($key, 'an int');

        return is_int($value)
            ? $value
            : throw self::wrongType($key, 'an int', get_debug_type($value));
    }

    public function bool(string $key, ?bool $default = null): bool
    {
        $value = $this->get($key) ?? $default ?? throw self::missing($key, 'a bool');

        return is_bool($value)
            ? $value
            : throw self::wrongType($key, 'a bool', get_debug_type($value));
    }

    /**
     * @param array<mixed>|null $default
     * @return array<mixed>
     */
    public function array(string $key, ?array $default = null): array
    {
        $value = $this->get($key) ?? $default ?? throw self::missing($key, 'an array');

        return is_array($value)
            ? $value
            : throw self::wrongType($key, 'an array', get_debug_type($value));
    }

    /**
     * An array of strings, such as a list of recipients, re-indexed as a list.
     *
     * @param list<string>|null $default
     * @return list<string>
     */
    public function stringList(string $key, ?array $default = null): array
    {
        $value = $this->get($key) ?? $default ?? throw self::missing($key, 'a list of strings');

        if (!is_array($value)) {
            throw self::wrongType($key, 'a list of strings', get_debug_type($value));
        }

        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new UnexpectedValueException(sprintf(
                    'Config "%s" must be a list of strings; one item is %s.',
                    $key,
                    get_debug_type($item),
                ));
            }
        }

        return array_values($value);
    }

    private static function missing(string $key, string $expected): UnexpectedValueException
    {
        return new UnexpectedValueException(sprintf(
            'Config "%s" is not set; expected %s.',
            $key,
            $expected,
        ));
    }

    /**
     * Takes the value's type, not the value, so a misplaced secret can't end
     * up in a logged stack trace.
     */
    private static function wrongType(
        string $key,
        string $expected,
        string $type,
    ): UnexpectedValueException {
        return new UnexpectedValueException(sprintf(
            'Config "%s" must be %s, got %s.',
            $key,
            $expected,
            $type,
        ));
    }
}
