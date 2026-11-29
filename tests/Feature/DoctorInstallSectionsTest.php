<?php

declare(strict_types=1);

use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Tests\Support\ShipXTesting;
use Core45\Shipping\Doctor\DoctorCheck;
use Illuminate\Support\Facades\Http;

/**
 * shipping:doctor points an agent at the INSTALL.md heading that fixes a failing check, so
 * every InPost check names one, verbatim.
 *
 * @return list<string>
 */
function inPostInstallHeadings(): array
{
    $lines = file(base_path('packages/coreshop-inpost/INSTALL.md'), FILE_IGNORE_NEW_LINES) ?: [];

    return array_values(array_map(
        static fn (string $line): string => trim(substr($line, 3)),
        array_filter($lines, static fn (string $line): bool => str_starts_with($line, '## ')),
    ));
}

/**
 * @return array<string, string> check id => the section it must name
 */
function expectedInstallSections(): array
{
    return [
        'inpost.diagnose_failed' => 'Migrations',
        'inpost.host_model_leftover' => 'Host adoption',
        'inpost.host_picker_leftover' => 'Host adoption',
        'inpost.picker_missing' => 'Composer',
        'inpost.locker_row_unbound' => 'Bind the row',
        'inpost.no_bound_row' => 'Bind the row',
        'inpost.points_empty' => 'Points sync and schedule',
        'inpost.sync_cron_invalid' => 'Points sync and schedule',
        'inpost.sync_stale' => 'Points sync and schedule',
        'inpost.shipx_not_configured' => 'ShipX credentials',
        'inpost.shipx_credentials_incomplete' => 'ShipX credentials',
        'inpost.shipx_organization' => 'ShipX credentials',
        'inpost.shipx_queue_sync' => 'Queue',
        'inpost.shipx_sender_incomplete' => 'InPost settings page',
        'inpost.shipx_pickup_incomplete' => 'InPost settings page',
    ];
}

it('names an INSTALL.md section in every check the InPost handler can report', function (): void {
    $source = (string) file_get_contents(base_path('packages/coreshop-inpost/src/Handlers/InPostLockerHandler.php'));
    $blocks = preg_split('/new DoctorCheck\(/', $source) ?: [];
    array_shift($blocks);

    expect($blocks)->not->toBeEmpty();

    foreach ($blocks as $block) {
        $end = strpos($block, "\n        );") ?: strpos($block, "\n            );") ?: strlen($block);
        expect(substr($block, 0, (int) $end))->toContain('installSection: ');
    }
});

it('points every failing InPost check at an existing INSTALL.md heading', function (bool $credentials, string $queue): void {
    ShipXTesting::configure(credentials: $credentials);
    config(['queue.default' => $queue, 'inpost.sync.cron' => 'not a cron', 'inpost.shipx.webhook_secret' => 'short']);
    Http::fake([ShipXTesting::url('/v1/organizations/4321') => Http::response(['error' => 'unauthorized'], 401)]);

    $headings = inPostInstallHeadings();
    $failing = array_values(array_filter(
        (new InPostLockerHandler)->diagnose(),
        static fn (DoctorCheck $check): bool => !$check->passed && str_starts_with($check->id, 'inpost.'),
    ));

    expect($failing)->not->toBeEmpty();

    foreach ($failing as $check) {
        expect($check->installSection)->not->toBeNull("{$check->id} names no INSTALL.md section")
            ->and($headings)->toContain($check->installSection);

        $expected = expectedInstallSections()[$check->id] ?? match (true) {
            str_starts_with($check->id, 'inpost.shipx_webhook_'), $check->id === 'inpost.shipx_trusted_proxies_wildcard' => 'Webhook',
            str_starts_with($check->id, 'inpost.returns_') => 'Returns',
            default => null,
        };

        expect($check->installSection)->toBe($expected, $check->id);
    }
})->with([
    'no credentials, sync queue' => [false, 'sync'],
    'credentials refused, real queue' => [true, 'database'],
]);
