<?php

declare(strict_types=1);

use App\Models\User;
use Core45\InPost\Models\PaczkomatPoint;
use Core45\InPost\Policies\PaczkomatPointPolicy;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Role;

function paczkomatStaffUser(bool $verified = true): User
{
    Role::findOrCreate('staff', 'web');

    $user = $verified ? User::factory()->create() : User::factory()->unverified()->create();
    $user->assignRole('staff');

    return $user;
}

it('maps the package model to the package policy', function (): void {
    expect(Gate::getPolicyFor(PaczkomatPoint::class))->toBeInstanceOf(PaczkomatPointPolicy::class);
});

it('lets a verified staff user read the points and nobody write them', function (): void {
    $staff = paczkomatStaffUser();
    $point = PaczkomatPoint::factory()->create();

    expect($staff->can('viewAny', PaczkomatPoint::class))->toBeTrue()
        ->and($staff->can('view', $point))->toBeTrue()
        ->and($staff->can('create', PaczkomatPoint::class))->toBeFalse()
        ->and($staff->can('update', $point))->toBeFalse()
        ->and($staff->can('delete', $point))->toBeFalse()
        ->and($staff->can('deleteAny', PaczkomatPoint::class))->toBeFalse()
        ->and($staff->can('restore', $point))->toBeFalse()
        ->and($staff->can('forceDelete', $point))->toBeFalse();
});

it('denies reading to a customer and to an unverified staff user', function (): void {
    expect(User::factory()->create()->can('viewAny', PaczkomatPoint::class))->toBeFalse()
        ->and(paczkomatStaffUser(verified: false)->can('viewAny', PaczkomatPoint::class))->toBeFalse();
});
