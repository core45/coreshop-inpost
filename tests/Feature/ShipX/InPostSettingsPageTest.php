<?php

declare(strict_types=1);

use App\Models\Currency;
use App\Models\SystemSetting;
use Core45\InPost\Enums\SendingMethod;
use Core45\InPost\Filament\InPostPlugin;
use Core45\InPost\Filament\Pages\InPostDispatchOrders;
use Core45\InPost\Filament\Pages\InPostSettingsPage;
use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Settings\InPostSettings;
use Core45\InPost\Tests\Support\ShipXTesting;
use Core45\Shipping\Shipments\OrderStatusSyncSetting;
use Core45\Shipping\Tests\Support\ShipmentTesting;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function (): void {
    ShipXTesting::configure();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function completeInPostForm(array $overrides = []): array
{
    return [
        'sending_method' => 'dispatch_order',
        'dropoff_point' => 'kra01m',
        'parcel_template' => 'medium',
        'label_format' => 'Pdf',
        'label_type' => 'A6',
        'insurance_amount' => '150.50',
        'cod_enabled' => false,
        'cod_max_amount' => '2500',
        'order_status_sync' => false,
        'sender_name' => 'Jan Kowalski',
        'sender_company' => 'Example Shop',
        'sender_street' => 'Przemysłowa',
        'sender_building_number' => '12',
        'sender_city' => 'Kraków',
        'sender_postcode' => '30-701',
        'sender_phone' => '600 700 800',
        'sender_email' => 'sklep@example.com',
        'pickup_name' => 'Magazyn',
        'pickup_phone' => '600700800',
        'pickup_email' => '',
        'pickup_street' => 'Przemysłowa',
        'pickup_building_number' => '12',
        'pickup_city' => 'Kraków',
        'pickup_postcode' => '30-701',
        ...$overrides,
    ];
}

it('is added to the admin panel by the package plugin', function (): void {
    $panel = Filament::getPanel('admin');

    expect($panel->hasPlugin('coreshop-inpost'))->toBeTrue()
        ->and($panel->getPages())->toContain(InPostSettingsPage::class, InPostDispatchOrders::class)
        ->and(InPostPlugin::make()->getId())->toBe('coreshop-inpost');
});

it('is forbidden without the system settings update permission', function (): void {
    $this->actingAs(ShipmentTesting::staff(['ViewAny:SystemSetting']));

    Livewire::test(InPostSettingsPage::class)->assertForbidden();
});

it('shows the config defaults until something is saved', function (): void {
    $this->actingAs(ShipmentTesting::staff(['Update:SystemSetting']));

    Livewire::test(InPostSettingsPage::class)
        ->assertOk()
        ->assertSet('data.sending_method', 'parcel_locker')
        ->assertSet('data.parcel_template', 'small')
        ->assertSet('data.cod_enabled', true)
        ->assertSet('data.cod_max_amount', '5000.00')
        ->assertSet('data.order_status_sync', false);
});

it('saves every value to system_settings and the readers follow it', function (): void {
    $this->actingAs(ShipmentTesting::staff(['Update:SystemSetting']));

    Livewire::test(InPostSettingsPage::class)
        ->fillForm(completeInPostForm())
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified();

    $settings = app(InPostSettings::class);

    expect(SystemSetting::query()->where('key', 'inpost.sending_method')->value('value'))->toBe('dispatch_order')
        // Off is this test's config default, so it is not stored.
        ->and(SystemSetting::query()->where('key', OrderStatusSyncSetting::KEY)->exists())->toBeFalse()
        ->and($settings->sendingMethod())->toBe(SendingMethod::DispatchOrder)
        ->and($settings->dropoffPoint())->toBe('KRA01M')
        ->and($settings->insuranceAmount())->toBe(15050)
        ->and($settings->codEnabled())->toBeFalse()
        ->and($settings->codMaxAmount())->toBe(250000)
        ->and($settings->senderIsComplete())->toBeTrue()
        ->and($settings->missingPickupFields())->toBe([])
        ->and(OrderStatusSyncSetting::isEnabled())->toBeFalse();

    Livewire::test(InPostSettingsPage::class)
        ->fillForm(completeInPostForm(['order_status_sync' => true]))
        ->call('save');

    expect(OrderStatusSyncSetting::isEnabled())->toBeTrue()
        ->and(SystemSetting::query()->where('key', OrderStatusSyncSetting::KEY)->value('value'))->toBe('1');
});

it('stores only what differs from the config defaults, so a later .env change still applies', function (): void {
    $this->actingAs(ShipmentTesting::staff(['Update:SystemSetting']));
    config(['inpost.shipments.sender.city' => 'Kraków']);

    Livewire::test(InPostSettingsPage::class)
        ->fillForm(['parcel_template' => 'medium'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(SystemSetting::query()->where('key', 'like', 'inpost.%')->pluck('value', 'key')->all())->toBe([InPostSettings::PARCEL_TEMPLATE => 'medium'])
        ->and(SystemSetting::query()->where('key', OrderStatusSyncSetting::KEY)->exists())->toBeFalse();

    config(['inpost.shipments.sending_method' => 'pop', 'inpost.cod.max_amount' => 300000, 'inpost.shipments.sender.city' => 'Warszawa']);
    $settings = app(InPostSettings::class);

    expect($settings->sendingMethod())->toBe(SendingMethod::Pop)
        ->and(InPostLockerHandler::codLimit($settings))->toBe(300000)
        ->and($settings->sender()['city'])->toBe('Warszawa');
});

it('returns a cleared field, or one set back to its default, to the config default', function (): void {
    $this->actingAs(ShipmentTesting::staff(['Update:SystemSetting']));
    config(['inpost.shipments.sender.city' => 'Kraków']);

    Livewire::test(InPostSettingsPage::class)
        ->fillForm(completeInPostForm(['sender_city' => 'Gdańsk']))
        ->call('save');

    expect(app(InPostSettings::class)->sender()['city'])->toBe('Gdańsk');

    Livewire::test(InPostSettingsPage::class)
        ->fillForm(completeInPostForm(['sender_city' => '', 'sending_method' => 'parcel_locker']))
        ->call('save')
        ->assertHasNoFormErrors();

    expect(SystemSetting::query()->whereIn('key', [InPostSettings::SENDER_PREFIX.'city', InPostSettings::SENDING_METHOD])->exists())->toBeFalse()
        ->and(app(InPostSettings::class)->sender()['city'])->toBe('Kraków');
});

it('sends a drop-off point from config in capitals, as the page stores it', function (): void {
    config(['inpost.shipments.dropoff_point' => 'kra01m']);

    expect(app(InPostSettings::class)->dropoffPoint())->toBe('KRA01M');
});

it('requires the cash on delivery limit only while cash on delivery is on', function (): void {
    $this->actingAs(ShipmentTesting::staff(['Update:SystemSetting']));

    Livewire::test(InPostSettingsPage::class)
        ->fillForm(completeInPostForm(['cod_enabled' => false, 'cod_max_amount' => '']))
        ->call('save')
        ->assertHasNoFormErrors();

    Livewire::test(InPostSettingsPage::class)
        ->fillForm(completeInPostForm(['cod_enabled' => true, 'cod_max_amount' => '']))
        ->call('save')
        ->assertHasFormErrors(['cod_max_amount' => 'required']);
});

it('validates the postcode, the phone and the email', function (): void {
    $this->actingAs(ShipmentTesting::staff(['Update:SystemSetting']));

    Livewire::test(InPostSettingsPage::class)
        ->fillForm(completeInPostForm(['sender_postcode' => '30701', 'sender_phone' => '12345', 'sender_email' => 'not-an-email']))
        ->call('save')
        ->assertHasFormErrors(['sender_postcode' => 'regex', 'sender_phone' => 'regex', 'sender_email' => 'email']);

    expect(SystemSetting::query()->where('key', 'like', 'inpost.%')->exists())->toBeFalse();
});

it('answers the cash on delivery questions from the settings page first, then config', function (): void {
    $handler = new InPostLockerHandler;
    $pln = Currency::query()->firstOrCreate(['code' => 'PLN'], ['symbol' => 'zł', 'main_currency' => true, 'active' => true, 'exchange_rate' => 1.0, 'iso4217_code' => 985]);
    config(['inpost.cod.enabled' => true, 'inpost.cod.max_amount' => 300000]);

    expect($handler->maxCashOnDeliveryAmount($pln))->toBe(300000);

    config(['system-settings' => [InPostSettings::COD_MAX_AMOUNT => '120000']]);
    expect($handler->maxCashOnDeliveryAmount($pln))->toBe(120000);

    config(['system-settings' => [InPostSettings::COD_ENABLED => '0']]);
    expect($handler->supportsCashOnDelivery())->toBeFalse()
        ->and($handler->maxCashOnDeliveryAmount($pln))->toBeNull();
});

it('marks each field as following the default or set on this page', function (): void {
    config(['system-settings' => [InPostSettings::SENDING_METHOD => 'pop', InPostSettings::SENDER_PREFIX.'city' => 'Kraków']]);
    $this->actingAs(ShipmentTesting::staff(['Update:SystemSetting']));

    $page = Livewire::test(InPostSettingsPage::class)
        ->assertSee(__('inpost::settings.hint.stored'))
        ->assertSee(__('inpost::settings.hint.default'))
        ->assertSee(__('inpost::settings.subheading'));

    expect($page->instance()->sourceHint('sending_method'))->toBe(__('inpost::settings.hint.stored'))
        ->and($page->instance()->sourceHint('sender_city'))->toBe(__('inpost::settings.hint.stored'))
        ->and($page->instance()->sourceHint('parcel_template'))->toBe(__('inpost::settings.hint.default'))
        ->and($page->instance()->sourceHint('order_status_sync'))->toBe(__('inpost::settings.hint.default'));

    // Saving the default value back stores nothing: the field follows the default again.
    $page->fillForm(completeInPostForm(['sending_method' => 'parcel_locker']))->call('save')->assertHasNoFormErrors();

    expect($page->instance()->sourceHint('sending_method'))->toBe(__('inpost::settings.hint.default'));
});
