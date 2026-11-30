<?php

declare(strict_types=1);

namespace Workbench\App\Models;

use Asignua\FilamentActivityLogPlus\Concerns\CausesActivityPlus;
use Asignua\FilamentActivityLogPlus\Concerns\LogsActivityPlus;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Spatie\Permission\Traits\HasRoles;
use Workbench\Database\Factories\UserFactory;

/**
 * The suite runs with integer keys, and with UUID keys when FILAMENT_ACTIVITY_LOG_PLUS_TEST_USER_KEY=uuid
 * (HasUuids is always used; uniqueIds() switches it on only then).
 *
 * @property int|string $id
 * @property string $name
 * @property string $email
 */
class User extends Authenticatable implements FilamentUser
{
    use CausesActivityPlus;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasRoles;
    use HasUuids;
    use LogsActivityPlus;

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token'];

    public static function usesUuidKeys(): bool
    {
        return getenv('FILAMENT_ACTIVITY_LOG_PLUS_TEST_USER_KEY') === 'uuid';
    }

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return self::usesUuidKeys() ? [$this->getKeyName()] : [];
    }

    protected function casts(): array
    {
        return ['password' => 'hashed'];
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }
}
