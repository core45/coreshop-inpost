<?php

declare(strict_types=1);

use App\Filament\Pages\ManageSettings;
use App\Models\SystemSetting;
use Core45\InPost\Settings\InPostSettings;
use Core45\InPost\Tests\Support\ShipXTesting;
use Core45\Shipping\Tests\Support\ShipmentTesting;
use Livewire\Livewire;

it('leaves the general settings page working and the inpost.* rows untouched when it saves', function (): void {
    ShipXTesting::configure();
    app(InPostSettings::class)->save([InPostSettings::SENDER_PREFIX.'name' => 'Jan Kowalski', 'shipping.order_status_sync' => '1']);
    $this->actingAs(ShipmentTesting::staff(['Update:SystemSetting', 'View:ManageSettings']));

    Livewire::test(ManageSettings::class)->assertOk()->call('save');

    expect(SystemSetting::query()->where('key', 'inpost.sender_name')->value('value'))->toBe('Jan Kowalski')
        ->and(SystemSetting::query()->where('key', 'shipping.order_status_sync')->value('value'))->toBe('1');
})->skip(!class_exists(ManageSettings::class), 'Needs the Coreshop host: ManageSettings is its own settings page.');
