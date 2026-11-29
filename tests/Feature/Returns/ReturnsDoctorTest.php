<?php

declare(strict_types=1);

use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Returns\InPostReturns;
use Core45\InPost\Tests\Feature\Returns\ReturnsTesting;
use Core45\Shipping\Doctor\DoctorCheck;
use Core45\Shipping\Doctor\DoctorSeverity;
use Core45\Shipping\Doctor\ShippingDoctor;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

/**
 * @return array<string, DoctorCheck>
 */
function returnsChecks(): array
{
    $checks = [];

    foreach ((new InPostLockerHandler)->diagnose() as $check) {
        if (str_starts_with($check->id, 'inpost.returns_')) {
            $checks[$check->id] = $check;
        }
    }

    return $checks;
}

it('reports Returns as not configured (optional) without failing and without calling InPost', function (): void {
    ReturnsTesting::configure(credentials: false, shipX: false);
    Http::fake();

    $checks = returnsChecks();

    expect(array_keys($checks))->toBe(['inpost.returns_not_configured'])
        ->and($checks['inpost.returns_not_configured']->passed)->toBeTrue()
        ->and($checks['inpost.returns_not_configured']->message)->toContain('not configured (optional)')
        ->and(ShippingDoctor::isOk(array_values($checks)))->toBeTrue();
    Http::assertNothingSent();
});

it('fails on half-set credentials and on a numeric organization id', function (): void {
    ReturnsTesting::configure(shipX: false);
    Http::fake();

    config(['inpost.returns.client_secret' => null]);
    $incomplete = returnsChecks();
    expect(array_keys($incomplete))->toBe(['inpost.returns_credentials_incomplete'])
        ->and($incomplete['inpost.returns_credentials_incomplete']->severity)->toBe(DoctorSeverity::Error)
        ->and($incomplete['inpost.returns_credentials_incomplete']->message)->toContain('INPOST_RETURNS_CLIENT_SECRET');

    config(['inpost.returns.client_secret' => ReturnsTesting::CLIENT_SECRET, 'inpost.returns.organization_id' => '4321']);
    expect(array_keys(returnsChecks()))->toBe(['inpost.returns_organization_id_invalid']);
    Http::assertNothingSent();
});

it('passes with credentials InPost accepts, and never prints the secret', function (): void {
    ReturnsTesting::configure(shipX: false);
    Http::fake([ReturnsTesting::tokenUrl() => Http::response(ReturnsTesting::tokenBody())]);

    expect(returnsChecks())->toBe([]);
    Http::assertSent(fn (Request $request): bool => ReturnsTesting::isTokenRequest($request));
});

it('fails when InPost refuses the credentials and only warns when it cannot be reached', function (): void {
    ReturnsTesting::configure(shipX: false);
    Http::fake([ReturnsTesting::tokenUrl() => Http::sequence()
        ->push(['error' => 'invalid_client'], 401)
        ->pushFailedConnection()]);

    $refused = returnsChecks();
    expect(array_keys($refused))->toBe(['inpost.returns_token_refused'])
        ->and($refused['inpost.returns_token_refused']->severity)->toBe(DoctorSeverity::Error)
        ->and($refused['inpost.returns_token_refused']->message)->not->toContain(ReturnsTesting::CLIENT_SECRET);

    $unreachable = returnsChecks();
    expect(array_keys($unreachable))->toBe(['inpost.returns_unreachable'])
        ->and($unreachable['inpost.returns_unreachable']->severity)->toBe(DoctorSeverity::Warning);
});

it('warns about an expiry below the InPost minimum of 7 days', function (): void {
    ReturnsTesting::configure(shipX: false);
    config(['inpost.returns.expiration_days' => 3]);
    Http::fake([ReturnsTesting::tokenUrl() => Http::response(ReturnsTesting::tokenBody())]);

    expect(array_keys(returnsChecks()))->toBe(['inpost.returns_expiration_days']);
});

it('warns about an expiry above the 60-day life of the label link, and caps it', function (): void {
    ReturnsTesting::configure(shipX: false);
    config(['inpost.returns.expiration_days' => 90]);
    Http::fake([ReturnsTesting::tokenUrl() => Http::response(ReturnsTesting::tokenBody())]);

    expect(array_keys(returnsChecks()))->toBe(['inpost.returns_expiration_days'])
        ->and(InPostReturns::expirationDays())->toBe(InPostReturns::MAX_LABEL_LINK_DAYS);

    config(['inpost.returns.expiration_days' => 60]);
    expect(returnsChecks())->toBe([]);
});

it('warns when Returns and ShipX point at different environments', function (): void {
    ReturnsTesting::configure();
    // ShipX is configured here: its own checks may call it, and must not fail the run.
    Http::fake([
        ReturnsTesting::tokenUrl() => Http::response(ReturnsTesting::tokenBody()),
        '*' => Http::response(['id' => 1, 'items' => []]),
    ]);

    expect(returnsChecks())->toBe([]);

    config(['inpost.shipx.sandbox' => false]);
    $checks = returnsChecks();

    expect(array_keys($checks))->toBe(['inpost.returns_sandbox_mismatch'])
        ->and($checks['inpost.returns_sandbox_mismatch']->severity)->toBe(DoctorSeverity::Warning)
        ->and($checks['inpost.returns_sandbox_mismatch']->installSection)->toBe('Returns');

    ReturnsTesting::configure(shipX: false);
    config(['inpost.shipx.sandbox' => false]);
    expect(returnsChecks())->toBe([]);
});

it('ships the same returns translation keys in English and Polish', function (): void {
    $keys = static fn (string $locale): array => array_keys(Arr::dot(require base_path("packages/coreshop-inpost/resources/lang/{$locale}/returns.php")));

    expect($keys('pl'))->toBe($keys('en'));
});

it('tells the admin when the "I checked the InPost Manager" button becomes available', function (): void {
    expect(__('inpost::shipx.dispatch.errors.outcome_unknown', [], 'en'))->toContain('"I checked the InPost Manager" (available a minute or two after this message)')
        ->and(__('inpost::shipx.dispatch.errors.outcome_unknown', [], 'pl'))->toContain('„Sprawdziłem w Managerze InPost” (dostępne minutę lub dwie po tym komunikacie)');
});
