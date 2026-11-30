<?php

declare(strict_types=1);

use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Tests\Support\ShipXTesting;
use Core45\Shipping\Doctor\DoctorCheck;
use Core45\Shipping\Doctor\DoctorSeverity;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    // A real queue: the sync-queue warning has its own test.
    config(['queue.default' => 'database']);
});

/**
 * @return array<string, DoctorCheck>
 */
function shipXChecks(): array
{
    $checks = [];

    foreach ((new InPostLockerHandler)->diagnose() as $check) {
        if (str_starts_with($check->id, 'inpost.shipx_')) {
            $checks[$check->id] = $check;
        }
    }

    return $checks;
}

it('only warns, and calls nothing, while ShipX has no credentials', function (): void {
    ShipXTesting::configure(credentials: false);
    Http::fake();

    $checks = shipXChecks();

    expect(array_keys($checks))->toBe(['inpost.shipx_not_configured'])
        ->and($checks['inpost.shipx_not_configured']->severity)->toBe(DoctorSeverity::Warning);
    Http::assertNothingSent();
});

it('fails when only one of the token and the organization id is set', function (): void {
    ShipXTesting::configure();
    config(['inpost.shipx.organization_id' => null]);

    expect(shipXChecks()['inpost.shipx_credentials_incomplete']->severity)->toBe(DoctorSeverity::Error);
});

it('warns while the sender data is incomplete and prints the webhook URL without its secret', function (): void {
    ShipXTesting::configure();
    Http::fake([ShipXTesting::url('/v1/organizations/4321') => Http::response(['id' => 4321, 'name' => 'Example Shop'])]);

    $checks = shipXChecks();

    expect(array_keys($checks))->toBe(['inpost.shipx_sender_incomplete', 'inpost.shipx_webhook_url'])
        ->and($checks['inpost.shipx_sender_incomplete']->severity)->toBe(DoctorSeverity::Warning)
        ->and($checks['inpost.shipx_sender_incomplete']->message)->toContain('name, street, building_number')
        ->and($checks['inpost.shipx_webhook_url']->passed)->toBeTrue()
        ->and($checks['inpost.shipx_webhook_url']->message)->toContain(url('/webhooks/inpost/shipx').'/{INPOST_SHIPX_WEBHOOK_SECRET}')
        ->and(json_encode(Arr::map($checks, fn (DoctorCheck $check): array => (array) $check)))->not->toContain(ShipXTesting::WEBHOOK_SECRET)->not->toContain(ShipXTesting::TOKEN);
});

it('passes with complete sender data and a reachable organization', function (): void {
    ShipXTesting::configure();
    ShipXTesting::completeSettings();
    Http::fake([ShipXTesting::url('/v1/organizations/4321') => Http::response(['id' => 4321])]);

    expect(array_keys(array_filter(shipXChecks(), fn (DoctorCheck $check): bool => !$check->passed)))->toBe([]);
});

it('warns that a sync queue polls nothing and runs webhook re-reads inside the request', function (): void {
    ShipXTesting::configure();
    ShipXTesting::completeSettings();
    config(['queue.default' => 'sync']);
    Http::fake([ShipXTesting::url('/v1/organizations/4321') => Http::response(['id' => 4321])]);

    $check = shipXChecks()['inpost.shipx_queue_sync'];

    expect($check->severity)->toBe(DoctorSeverity::Warning)
        ->and($check->anchor)->toBe('QUEUE_CONNECTION');
});

it('fails when ShipX refuses the organization', function (): void {
    ShipXTesting::configure();
    ShipXTesting::completeSettings();
    Http::fake([ShipXTesting::url('/v1/organizations/4321') => Http::response(['error' => 'token_invalid', 'message' => 'Token is invalid'], 401)]);

    $check = shipXChecks()['inpost.shipx_organization'];

    expect($check->severity)->toBe(DoctorSeverity::Error)
        ->and($check->message)->toContain('token_invalid')->not->toContain(ShipXTesting::TOKEN);
});

it('warns about a missing webhook secret and a wildcard proxy trust', function (): void {
    ShipXTesting::configure();
    ShipXTesting::completeSettings();
    config(['inpost.shipx.webhook_secret' => '', 'trustedproxy.proxies' => '*']);
    Http::fake([ShipXTesting::url('/v1/organizations/4321') => Http::response(['id' => 4321])]);

    $checks = shipXChecks();

    expect($checks)->toHaveKeys(['inpost.shipx_webhook_secret_missing', 'inpost.shipx_trusted_proxies_wildcard'])
        ->and($checks['inpost.shipx_trusted_proxies_wildcard']->severity)->toBe(DoctorSeverity::Warning);
});

it('fails on a trust-any-peer TRUSTED_PROXIES while the webhook is on', function (mixed $proxies): void {
    ShipXTesting::configure();
    ShipXTesting::completeSettings();
    config(['trustedproxy.proxies' => $proxies]);
    Http::fake([ShipXTesting::url('/v1/organizations/4321') => Http::response(['id' => 4321])]);

    expect(shipXChecks()['inpost.shipx_trusted_proxies_wildcard']->severity)->toBe(DoctorSeverity::Error);
})->with([
    'star' => '*',
    'double star' => '**',
    'REMOTE_ADDR' => 'REMOTE_ADDR',
    'IPv4 everything in a list' => '10.0.0.1, 0.0.0.0/0',
    'IPv6 everything' => '::/0',
    'array' => [['10.0.0.1', '*']],
]);

it('accepts an explicit proxy list', function (): void {
    ShipXTesting::configure();
    ShipXTesting::completeSettings();
    config(['trustedproxy.proxies' => '10.0.0.1, 192.168.0.0/16']);
    Http::fake([ShipXTesting::url('/v1/organizations/4321') => Http::response(['id' => 4321])]);

    expect(shipXChecks())->not->toHaveKey('inpost.shipx_trusted_proxies_wildcard');
});

it('fails on a webhook secret the route can never match', function (string $secret): void {
    ShipXTesting::configure();
    ShipXTesting::completeSettings();
    config(['inpost.shipx.webhook_secret' => $secret]);
    Http::fake([ShipXTesting::url('/v1/organizations/4321') => Http::response(['id' => 4321])]);

    $check = shipXChecks()['inpost.shipx_webhook_secret_invalid'];

    expect($check->severity)->toBe(DoctorSeverity::Error)
        ->and($check->message)->not->toContain('404 log');
})->with(['base64 with slash' => 'abc/def+ghi=jklmnopqr', 'too short' => 'short']);

it('ships the same translation keys in English and Polish', function (string $file): void {
    $keys = static fn (string $locale): array => array_keys(Arr::dot(require base_path("packages/coreshop-inpost/resources/lang/{$locale}/{$file}.php")));

    expect($keys('pl'))->toBe($keys('en'));
})->with(['shipx', 'settings']);
