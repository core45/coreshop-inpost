<?php

declare(strict_types=1);

namespace Core45\InPost\Filament\Pages;

use BackedEnum;
use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Shipments\DispatchOrders;
use Core45\InPost\ShipX\ShipXClient;
use Core45\Shipping\Contracts\Capabilities\OrdersPickups;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\ShipmentService;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * Courier pickups (D7 sending method 'dispatch_order'): confirmed InPost shipments, with a
 * bulk "Order courier pickup" action and a per-row refresh of the dispatch order.
 *
 * Orders go through the handler's OrdersPickups capability (shipping-core). The page lives in
 * the package because it lists one carrier's shipments across orders. Visible to staff who may view orders, while
 * ShipX is configured; every action re-checks the update ability on each shipment's order.
 */
final class InPostDispatchOrders extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?string $slug = 'inpost-dispatch-orders';

    protected static ?int $navigationSort = 111;

    public static function canAccess(): bool
    {
        return ShipXClient::isConfigured() && Gate::allows('viewAny', Shipment::class);
    }

    public static function getNavigationGroup(): ?string
    {
        $group = config('inpost.filament.navigation_group');

        return is_string($group) && $group !== '' ? $group : null;
    }

    public static function getNavigationLabel(): string
    {
        return __('inpost::shipx.dispatch.navigation_label');
    }

    public function getTitle(): string
    {
        return __('inpost::shipx.dispatch.title');
    }

    public function getSubheading(): string
    {
        return __('inpost::shipx.dispatch.subheading');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(Shipment::query()
                ->with('order')
                ->where('handler', InPostLockerHandler::KEY)
                ->where('is_return', false)
                ->whereNotNull('external_id')
                ->where('status', ShipmentStatus::Confirmed->value))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('order.uuid')
                    ->label(__('inpost::shipx.dispatch.columns.order'))
                    ->searchable(),
                TextColumn::make('tracking_number')
                    ->label(__('inpost::shipx.dispatch.columns.tracking_number'))
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('target_point_code')
                    ->label(__('inpost::shipx.dispatch.columns.target_point'))
                    ->placeholder('-'),
                TextColumn::make('sending_method')
                    ->label(__('inpost::shipx.dispatch.columns.sending_method'))
                    ->state(fn (Shipment $record): string => DispatchOrders::sendingMethod($record)?->label() ?? '-'),
                TextColumn::make('dispatch_order')
                    ->label(__('inpost::shipx.dispatch.columns.dispatch_order'))
                    ->state(fn (Shipment $record): string => DispatchOrders::dispatchOrderId($record) ?? '-'),
                TextColumn::make('dispatch_order_number')
                    ->label(__('inpost::shipx.dispatch.columns.dispatch_order_number'))
                    ->state(fn (Shipment $record): string => self::metaValue($record, 'external_id')),
                TextColumn::make('dispatch_order_status')
                    ->label(__('inpost::shipx.dispatch.columns.dispatch_order_status'))
                    ->state(fn (Shipment $record): string => self::metaValue($record, 'status')),
                TextColumn::make('confirmed_at')
                    ->label(__('inpost::shipx.dispatch.columns.confirmed_at'))
                    ->dateTime()
                    ->placeholder('-'),
            ])
            ->recordActions([
                Action::make('clearPendingDispatchOrder')
                    ->label(__('inpost::shipx.dispatch.actions.clear_pending'))
                    ->icon(Heroicon::OutlinedCheckBadge)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription(__('inpost::shipx.dispatch.actions.clear_pending_description'))
                    ->visible(fn (Shipment $record): bool => DispatchOrders::canClearPending($record))
                    ->authorize(fn (Shipment $record): bool => Gate::allows('update', $record))
                    ->action(function (Shipment $record): void {
                        if (!app(DispatchOrders::class)->clearPending($record)) {
                            // Its dispatch order id arrived, or another admin cleared it meanwhile.
                            Notification::make()->title(__('inpost::shipx.dispatch.notifications.not_cleared'))->warning()->send();

                            return;
                        }

                        Notification::make()->title(__('inpost::shipx.dispatch.notifications.cleared'))->success()->send();
                    }),
                Action::make('refreshDispatchOrder')
                    ->label(__('inpost::shipx.dispatch.actions.refresh'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (Shipment $record): bool => DispatchOrders::dispatchOrderId($record) !== null)
                    ->authorize(fn (Shipment $record): bool => Gate::allows('update', $record))
                    ->action(function (Shipment $record): void {
                        try {
                            app(DispatchOrders::class)->refresh($record);
                        } catch (ShipmentOperationFailed $exception) {
                            self::notifyFailure($exception->getMessage());

                            return;
                        }

                        Notification::make()->title(__('inpost::shipx.dispatch.notifications.refreshed'))->success()->send();
                    }),
            ])
            ->toolbarActions([
                BulkAction::make('orderCourierPickup')
                    ->label(__('inpost::shipx.dispatch.actions.order'))
                    ->icon(Heroicon::OutlinedTruck)
                    ->requiresConfirmation()
                    ->authorize(fn (): bool => Gate::allows('viewAny', Shipment::class))
                    ->action(function (Collection $records): void {
                        $shipments = array_values($records->all());

                        foreach ($shipments as $shipment) {
                            if (!$shipment instanceof Shipment || Gate::denies('update', $shipment)) {
                                self::notifyFailure(__('inpost::shipx.dispatch.errors.forbidden'));

                                return;
                            }
                        }

                        try {
                            /** @var non-empty-list<Shipment> $shipments */
                            $id = app(ShipmentService::class)->handlerWith(InPostLockerHandler::KEY, OrdersPickups::class)->orderPickup($shipments);
                        } catch (ShipmentOperationFailed $exception) {
                            self::notifyFailure($exception->getMessage());

                            return;
                        } catch (DeadlockException|QueryException $exception) {
                            // A lock timeout or deadlock while claiming or storing: the claim
                            // may stand (the pickup may have been ordered), so say so.
                            Log::warning('inpost: courier pickup stopped by a database error', ['exception' => $exception::class, 'message' => mb_substr($exception->getMessage(), 0, 300)]);
                            self::notifyFailure(__('inpost::shipx.dispatch.errors.database'));

                            return;
                        }

                        Notification::make()
                            ->title(__('inpost::shipx.dispatch.notifications.ordered', ['id' => $id]))
                            ->success()
                            ->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    private static function metaValue(Shipment $record, string $key): string
    {
        $value = $record->meta['dispatch_order'][$key] ?? null;

        return is_scalar($value) && (string) $value !== '' ? (string) $value : '-';
    }

    private static function notifyFailure(string $message): void
    {
        Notification::make()
            ->title(__('inpost::shipx.dispatch.notifications.failed'))
            ->body($message)
            ->danger()
            ->persistent()
            ->send();
    }
}
