<?php

declare(strict_types=1);

namespace Asignua\FilamentActivityLogPlus\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * The activities of a subject or a causer. Since 1.4 `subject_id` / `causer_id` are strings (integer, UUID and ULID
 * keys fit), so the parent key is bound as a string, lazy and eager: Laravel eager-loads an integer key with
 * `whereIntegerInRaw()` (`"subject_id" in (1, 2)`), which PostgreSQL refuses on a varchar column
 * ("operator does not exist: character varying = integer") and MySQL answers without the index. A string binding also
 * works on an install whose columns are still integers.
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends MorphMany<TRelatedModel, TDeclaringModel>
 */
class StringKeyMorphMany extends MorphMany
{
    /**
     * `$parent->morphMany($related, $name)`, with the keys bound as strings.
     *
     * @template TRelated of Model
     * @template TParent of Model
     *
     * @param TParent                $parent
     * @param class-string<TRelated> $related
     *
     * @return self<TRelated, TParent>
     */
    public static function of(Model $parent, string $related, string $name): self
    {
        $instance = new $related;

        if ($instance->getConnectionName() === null) {
            $instance->setConnection($parent->getConnectionName());
        }

        $table = $instance->getTable();

        return new self($instance->newQuery(), $parent, $table.'.'.$name.'_type', $table.'.'.$name.'_id', $parent->getKeyName());
    }

    public function getParentKey()
    {
        $key = parent::getParentKey();

        return is_int($key) ? (string) $key : $key;
    }

    /**
     * @param array<int, TDeclaringModel> $models
     * @param string|null                 $key
     *
     * @return array<int, mixed>
     */
    protected function getKeys(array $models, $key = null)
    {
        return array_map(static fn (mixed $value): mixed => is_int($value) ? (string) $value : $value, parent::getKeys($models, $key));
    }

    /**
     * @param string $key
     */
    protected function whereInMethod(Model $model, $key)
    {
        return 'whereIn';
    }
}
