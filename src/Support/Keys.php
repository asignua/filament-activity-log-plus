<?php

declare(strict_types=1);

namespace Asignua\FilamentActivityLogPlus\Support;

/**
 * Keys of host records (subjects, causers, roles) are integers, UUIDs, ULIDs or any string.
 * A string column hands an integer key back as "42", so keys are compared as strings and a
 * string is turned into an int only when it is the canonical form of one ("42", not "042").
 */
final class Keys
{
    /**
     * Two keys name the same record.
     */
    public static function same(int|string|null $a, int|string|null $b): bool
    {
        return $a !== null && $b !== null && (string) $a === (string) $b;
    }

    /**
     * A stored or outside key: an int for the canonical form of an integer, any other
     * non-empty string as is; null for anything else.
     */
    public static function normalize(mixed $id): int|string|null
    {
        if (is_int($id)) {
            return $id;
        }

        if (!is_string($id) || $id === '') {
            return null;
        }

        return preg_match('/^(0|-?[1-9]\d{0,17})$/', $id) === 1 ? (int) $id : $id;
    }

    /**
     * The value to compare a key column with: a string fits an integer column as well as a
     * string one, and keeps a string column's index usable (MySQL would cast the column
     * otherwise).
     */
    public static function column(int|string $id): string
    {
        return (string) $id;
    }
}
