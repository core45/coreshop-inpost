<?php

declare(strict_types=1);

namespace Core45\InPost\Policies;

use App\Models\User;
use Core45\InPost\Models\PaczkomatPoint;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * PaczkomatPoint has no Filament resource and no AI query endpoint, so Shield never generated
 * View(Any):PaczkomatPoint permission rows, and none are seeded: gating on the usual
 * `Ability:Model` permission would deny every user, super_admin included.
 *
 * Read access goes instead to any user who can enter the admin panel, the same condition the
 * Coreshop User::canAccessPanel() checks (email verified and User::$is_staff), because this is
 * non-personal reference data (InPost point locations). $is_staff is an accessor of
 * App\Models\User only, hence the instanceof. Every write is denied: only inpost:sync-points
 * writes the table. Registered explicitly with Gate::policy() by InPostServiceProvider.
 */
final class PaczkomatPointPolicy
{
    public function viewAny(AuthUser $authUser): bool
    {
        return self::isStaff($authUser);
    }

    public function view(AuthUser $authUser, PaczkomatPoint $paczkomatPoint): bool
    {
        return self::isStaff($authUser);
    }

    public function create(AuthUser $authUser): bool
    {
        return false;
    }

    public function update(AuthUser $authUser, PaczkomatPoint $paczkomatPoint): bool
    {
        return false;
    }

    public function delete(AuthUser $authUser, PaczkomatPoint $paczkomatPoint): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restore(AuthUser $authUser, PaczkomatPoint $paczkomatPoint): bool
    {
        return false;
    }

    public function forceDelete(AuthUser $authUser, PaczkomatPoint $paczkomatPoint): bool
    {
        return false;
    }

    private static function isStaff(AuthUser $authUser): bool
    {
        return $authUser instanceof User && $authUser->email_verified_at !== null && $authUser->is_staff;
    }
}
