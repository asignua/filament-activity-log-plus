<?php

declare(strict_types=1);

namespace Asignua\FilamentActivityLogPlus\Concerns;

use Asignua\FilamentActivityLogPlus\Relations\StringKeyMorphMany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Models\Concerns\CausesActivity;
use Spatie\Activitylog\Support\Config;

/**
 * Use instead of spatie's `CausesActivity` on the user model (it includes it): `activitiesAsCauser()` binds the user
 * key as a string, so eager loading it works on PostgreSQL against the string `causer_id` of 1.4
 * ({@see StringKeyMorphMany}).
 *
 * @mixin Model
 */
trait CausesActivityPlus
{
    use CausesActivity;

    /**
     * @return MorphMany<Activity, $this>
     */
    public function activitiesAsCauser(): MorphMany
    {
        /** @var class-string<Activity> $model */
        $model = Config::activityModel();

        return StringKeyMorphMany::of($this, $model, 'causer');
    }
}
