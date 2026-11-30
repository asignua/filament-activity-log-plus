<?php

declare(strict_types=1);

namespace Asignua\FilamentActivityLogPlus\Support;

use Illuminate\Database\Eloquent\Model;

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
     * A stored or outside key, without knowing the model (reading `subject_id` / `causer_id` back): an int for the
     * canonical form of an integer within PHP_INT_MAX ("42", "0", "-1"), any other non-empty string ("042", a UUID /
     * ULID, a number too big for an int) as is; null for anything else. To look a record up, use forModel().
     */
    public static function normalize(mixed $id): int|string|null
    {
        if (is_int($id)) {
            return $id;
        }

        if (!is_string($id) || $id === '') {
            return null;
        }

        return self::integer($id, true) ?? $id;
    }

    /**
     * A key that fits the model: for an integer key an int (an int, or the canonical form of a non-negative integer
     * within PHP_INT_MAX), for a string key the key as a string (never cast: "000123" and "42" stay what they are);
     * null when it cannot be one.
     *
     * @param class-string<Model>|Model $model
     */
    public static function forModel(Model|string $model, mixed $id): int|string|null
    {
        $model = is_string($model) ? new $model : $model;

        return self::forType($model->getKeyType(), $id);
    }

    /**
     * Like forModel(), for a key type ("int", "integer", "string").
     */
    public static function forType(string $keyType, mixed $id): int|string|null
    {
        if (in_array($keyType, ['int', 'integer'], true)) {
            $id = self::integer($id, false);

            return $id !== null && $id >= 0 ? $id : null;
        }

        if (is_int($id)) {
            return (string) $id;
        }

        return is_string($id) && $id !== '' && strlen($id) <= 64 ? $id : null;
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

    /**
     * An int, or the canonical form of an integer that fits one; null otherwise.
     */
    private static function integer(mixed $id, bool $negative): ?int
    {
        if (is_int($id)) {
            return $id;
        }

        if (!is_string($id) || preg_match($negative ? '/^(0|-?[1-9]\d*)$/' : '/^(0|[1-9]\d*)$/', $id) !== 1) {
            return null;
        }

        $int = filter_var($id, FILTER_VALIDATE_INT);

        return $int === false ? null : $int;
    }
}
