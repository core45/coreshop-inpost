<?php

declare(strict_types=1);

use App\Filament\Resources\Orders\Pages\EditOrder;
use Core45\InPost\Notifications\ReturnCreatedNotification;
use Core45\InPost\Tests\Feature\Returns\ReturnsTesting;
use Core45\Shipping\Filament\RelationManagers\ShipmentsRelationManager;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Tests\Support\ShipmentTesting;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function (): void {
    Notification::fake();
    $this->actingAs(ShipmentTesting::staff());
});

it('hides Create return for InPost while Returns is not configured', function (): void {
    ReturnsTesting::configure(credentials: false);
    Http::fake();
    $original = ReturnsTesting::delivered();

    Livewire::test(ShipmentsRelationManager::class, ['ownerRecord' => $original->order, 'pageClass' => EditOrder::class])
        ->assertActionHidden(TestAction::make('createReturn')->table($original));
    Http::assertNothingSent();
});

it('creates an InPost return from the admin action and shows its code on the row', function (): void {
    ReturnsTesting::configure();
    Http::fake([
        ReturnsTesting::tokenUrl() => Http::response(ReturnsTesting::tokenBody()),
        ReturnsTesting::shipmentsUrl() => Http::response(ReturnsTesting::createdBody(), 201),
    ]);
    $original = ReturnsTesting::delivered();

    Livewire::test(ShipmentsRelationManager::class, ['ownerRecord' => $original->order, 'pageClass' => EditOrder::class])
        ->assertActionVisible(TestAction::make('createReturn')->table($original))
        ->callAction(TestAction::make('createReturn')->table($original))
        ->assertNotified(__('coreshop-shipping::shipments.notifications.return_created'));

    $return = Shipment::query()->where('is_return', true)->sole();

    Livewire::test(ShipmentsRelationManager::class, ['ownerRecord' => $original->order, 'pageClass' => EditOrder::class])
        ->assertTableColumnStateSet('return_code', ReturnsTesting::DROP_OFF_CODE, $return)
        ->assertTableColumnStateSet('tracking_number', ReturnsTesting::TRACKING_NUMBER, $return)
        ->assertActionHidden(TestAction::make('createReturn')->table($original))
        ->assertActionHidden(TestAction::make('cancelShipment')->table($return))
        ->assertActionHidden(TestAction::make('downloadLabel')->table($return));
    Notification::assertSentOnDemandTimes(ReturnCreatedNotification::class, 1);
});
