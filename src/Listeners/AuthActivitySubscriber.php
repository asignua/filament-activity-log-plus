<?php

declare(strict_types=1);

namespace Asignua\FilamentActivityLogPlus\Listeners;

use Asignua\FilamentActivityLogPlus\Support\Keys;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;

/**
 * Authentication events and role changes in the log (`log_auth`).
 *
 * Login and logout answer "who did it" even when the change itself left no trace. Failed
 * attempts are the cheapest signal of a password-guessing run against the panel; the volume
 * is bounded by pruning. A role change is its own entry: spatie/laravel-permission writes it
 * to a pivot, so it never shows in the diff of the user (the same problem as every pivot).
 * The role events are silent unless `permission.events_enabled` is on, which the service
 * provider forces when `log_auth` is enabled.
 *
 * Event names: login, logout, login_failed, lockout, role_attached, role_detached.
 */
class AuthActivitySubscriber
{
    public function subscribe(Dispatcher $events): void
    {
        $events->listen(Login::class, [self::class, 'handleLogin']);
        $events->listen(Logout::class, [self::class, 'handleLogout']);
        $events->listen(Failed::class, [self::class, 'handleFailed']);
        $events->listen(Lockout::class, [self::class, 'handleLockout']);

        // spatie/laravel-permission renamed the classes in v7 (`RoleAttachedEvent`); v6.15+ fires
        // `RoleAttached`. The names are strings on purpose: the package is optional.
        foreach (['RoleAttached', 'RoleAttachedEvent'] as $class) {
            $events->listen('Spatie\\Permission\\Events\\'.$class, [self::class, 'handleRoleAttached']);
        }

        foreach (['RoleDetached', 'RoleDetachedEvent'] as $class) {
            $events->listen('Spatie\\Permission\\Events\\'.$class, [self::class, 'handleRoleDetached']);
        }
    }

    public function handleLogin(Login $event): void
    {
        $this->authActivity('login', $event->user, ['guard' => $event->guard]);
    }

    public function handleLogout(Logout $event): void
    {
        $this->authActivity('logout', $event->user, ['guard' => $event->guard]);
    }

    public function handleFailed(Failed $event): void
    {
        // There may be no subject at all (an unknown email): what is left is the attempt
        // itself with the address and the IP, which is exactly why it is logged.
        // The user of a failed attempt is the TARGET, not the actor: whoever typed the wrong
        // password is unknown, so the account is the subject and the causer stays empty.
        // Otherwise a password-guessing run would read as the victim's own actions.
        $this->authActivity('login_failed', $event->user, [
            'guard' => $event->guard,
            'email' => $this->attemptedLogin($event->credentials),
        ], actor: false);
    }

    public function handleLockout(Lockout $event): void
    {
        $this->authActivity('lockout', null, [
            'email' => $this->attemptedLogin((array) $event->request->only(['email', 'login'])),
        ]);
    }

    public function handleRoleAttached(object $event): void
    {
        $this->roleEvent('role_attached', $event);
    }

    public function handleRoleDetached(object $event): void
    {
        $this->roleEvent('role_detached', $event);
    }

    /**
     * @param array<string, mixed> $properties
     * @param bool                 $actor      Is the user also the one who acted (false for a failed attempt)?
     */
    private function authActivity(string $event, ?Authenticatable $user, array $properties, bool $actor = true): void
    {
        if (!$this->enabled()) {
            return;
        }

        $logger = activity('auth')->event($event);

        if ($user instanceof Model) {
            $logger->performedOn($user);
        }

        if ($user instanceof Model && $actor) {
            $logger->causedBy($user);
        } else {
            $logger->causedByAnonymous();
        }

        $logger->withProperties(array_filter($properties, static fn (mixed $value): bool => $value !== null))
            ->log($event);
    }

    private function roleEvent(string $event, object $payload): void
    {
        $model = $payload->model ?? null;

        if ($model instanceof Model) {
            $this->roleActivity($event, $model, $payload->rolesOrIds ?? []);
        }
    }

    private function roleActivity(string $event, Model $model, mixed $rolesOrIds): void
    {
        if (!$this->enabled()) {
            return;
        }

        activity('auth')
            ->performedOn($model)
            ->event($event)
            ->withProperties(['roles' => $this->roleNames($rolesOrIds)])
            ->log($event);
    }

    /**
     * spatie passes ANYTHING to the event: ids, names or role models (see the docblock of
     * RoleAttachedEvent). The log must hold the NAME: an id means nothing a year later.
     *
     * @return list<string>
     */
    private function roleNames(mixed $rolesOrIds): array
    {
        $names = [];
        /** @var array<string, array{int|string, mixed}> $ids key => [the key fitted to the role model, as given] */
        $ids = [];
        /** @var class-string<Model>|null $roleModel */
        $roleModel = null;

        foreach (is_iterable($rolesOrIds) ? $rolesOrIds : [$rolesOrIds] as $role) {
            if ($role instanceof Model) {
                $name = $role->getAttribute('name');
                $names[] = is_string($name) ? $name : (string) $role->getKey();

                continue;
            }

            // A value that fits the role model's key may be an id: with integer keys a whole number ("42", not
            // "042" or "admin"), with UUID / ULID / string keys any string (a name when no such role exists).
            // Only such values reach whereKey(), so a name never meets an integer key column.
            $roleModel ??= $this->roleModel();
            $key = $roleModel === null ? null : Keys::forModel($roleModel, $role);

            if ($key !== null) {
                $ids[(string) $key] = [$key, $role];

                continue;
            }

            if (is_scalar($role) && !is_bool($role) && (string) $role !== '') {
                $names[] = (string) $role;
            }
        }

        if ($ids !== [] && $roleModel !== null) {
            $found = $roleModel::query()->whereKey(array_column($ids, 0))->get();

            foreach ($ids as [$id, $given]) {
                $role = $found->first(static fn (Model $role): bool => Keys::same($role->getKey(), $id));

                if ($role === null) {
                    // A string that is no role's key is a name; a missing integer id is dropped.
                    if (is_string($given) && !ctype_digit($given)) {
                        $names[] = $given;
                    }

                    continue;
                }

                $name = $role->getAttribute('name');
                $names[] = is_string($name) ? $name : (string) $role->getKey();
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @return class-string<Model>|null
     */
    private function roleModel(): ?string
    {
        $roleModel = config('permission.models.role');

        return is_string($roleModel) && is_a($roleModel, Model::class, true) ? $roleModel : null;
    }

    /**
     * @param array<string, mixed> $credentials
     */
    private function attemptedLogin(array $credentials): ?string
    {
        foreach (['email', 'login', 'username'] as $field) {
            $value = $credentials[$field] ?? null;

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function enabled(): bool
    {
        return (bool) config('activity-log-plus.enabled', true)
            && (bool) config('activity-log-plus.log_auth', true);
    }
}
