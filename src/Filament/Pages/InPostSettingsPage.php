<?php

declare(strict_types=1);

namespace Core45\InPost\Filament\Pages;

use App\Models\SystemSetting;
use BackedEnum;
use Core45\InPost\Enums\LabelFormat;
use Core45\InPost\Enums\LabelType;
use Core45\InPost\Enums\ParcelTemplate;
use Core45\InPost\Enums\SendingMethod;
use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Settings\InPostSettings;
use Core45\Shipping\Shipments\OrderStatusSyncSetting;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * The per-client InPost values (D5, D7, D8): sending method and drop-off point, sender and
 * pickup data, parcel size, labels, insurance, cash on delivery and the order status sync.
 * Stored in system_settings (inpost.* keys and shipping.order_status_sync) with config
 * fallbacks; only values that differ from the config default are stored, and an emptied field
 * goes back to it (InPostSettings::save()): a value equal to the default is not stored either,
 * so it keeps following the default when .env or config changes later. Each field's hint says
 * whether it follows the default or is set here (sourceHint()). Secrets stay in .env and are
 * never shown here.
 *
 * Guarded like ManageSettings: the SystemSetting update ability (Update:SystemSetting),
 * checked again inside save().
 *
 * @property Schema $form
 */
final class InPostSettingsPage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?string $slug = 'inpost-settings';

    protected static ?int $navigationSort = 110;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return Gate::allows('update', new SystemSetting);
    }

    public static function getNavigationGroup(): ?string
    {
        $group = config('inpost.filament.navigation_group');

        return is_string($group) && $group !== '' ? $group : null;
    }

    public static function getNavigationLabel(): string
    {
        return __('inpost::settings.navigation_label');
    }

    public function getTitle(): string
    {
        return __('inpost::settings.title');
    }

    public function getSubheading(): string
    {
        return __('inpost::settings.subheading');
    }

    public function mount(): void
    {
        $this->form->fill($this->currentState());
    }

    /**
     * @return array<string, mixed>
     */
    public function currentState(): array
    {
        $settings = app(InPostSettings::class);
        $state = [
            'sending_method' => $settings->sendingMethod()->value,
            'dropoff_point' => $settings->dropoffPoint(),
            'parcel_template' => $settings->parcelTemplate()->value,
            'label_format' => $settings->labelFormat()->value,
            'label_type' => $settings->labelType()->value,
            'insurance_amount' => self::major($settings->insuranceAmount()),
            'cod_enabled' => $settings->codEnabled(),
            'cod_max_amount' => self::major(InPostLockerHandler::codLimit($settings)),
            'order_status_sync' => $settings->orderStatusSync(),
        ];

        foreach ($settings->sender() as $field => $value) {
            $state['sender_'.$field] = $value;
        }

        foreach ($settings->pickup() as $field => $value) {
            $state['pickup_'.$field] = $value;
        }

        return $state;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('inpost::settings.sections.sending'))
                    ->columns(2)
                    ->schema([
                        Select::make('sending_method')
                            ->label(__('inpost::settings.fields.sending_method'))
                            ->hint(fn (): string => $this->sourceHint('sending_method'))
                            ->helperText(__('inpost::settings.help.sending_method'))
                            ->options(SendingMethod::options())
                            ->required(),
                        TextInput::make('dropoff_point')
                            ->label(__('inpost::settings.fields.dropoff_point'))
                            ->hint(fn (): string => $this->sourceHint('dropoff_point'))
                            ->helperText(__('inpost::settings.help.dropoff_point'))
                            ->regex('/^[A-Za-z0-9-]{3,32}$/')
                            ->maxLength(32),
                        Select::make('parcel_template')
                            ->label(__('inpost::settings.fields.parcel_template'))
                            ->hint(fn (): string => $this->sourceHint('parcel_template'))
                            ->helperText(__('inpost::settings.help.parcel_template'))
                            ->options(ParcelTemplate::options())
                            ->required(),
                        TextInput::make('insurance_amount')
                            ->label(__('inpost::settings.fields.insurance_amount'))
                            ->hint(fn (): string => $this->sourceHint('insurance_amount'))
                            ->numeric()
                            ->minValue(0)
                            ->step(0.01)
                            ->suffix(InPostLockerHandler::CASH_ON_DELIVERY_CURRENCY),
                        Select::make('label_format')
                            ->label(__('inpost::settings.fields.label_format'))
                            ->hint(fn (): string => $this->sourceHint('label_format'))
                            ->options(LabelFormat::options())
                            ->required(),
                        Select::make('label_type')
                            ->label(__('inpost::settings.fields.label_type'))
                            ->hint(fn (): string => $this->sourceHint('label_type'))
                            ->options(LabelType::options())
                            ->required(),
                    ]),
                Section::make(__('inpost::settings.sections.cod'))
                    ->columns(2)
                    ->schema([
                        Toggle::make('cod_enabled')
                            ->label(__('inpost::settings.fields.cod_enabled'))
                            ->hint(fn (): string => $this->sourceHint('cod_enabled'))
                            ->inline(false)
                            ->live(),
                        TextInput::make('cod_max_amount')
                            ->label(__('inpost::settings.fields.cod_max_amount'))
                            ->hint(fn (): string => $this->sourceHint('cod_max_amount'))
                            ->helperText(__('inpost::settings.help.cod_max_amount'))
                            ->numeric()
                            ->minValue(0.01)
                            ->step(0.01)
                            ->required(fn (Get $get): bool => (bool) $get('cod_enabled'))
                            ->suffix(InPostLockerHandler::CASH_ON_DELIVERY_CURRENCY),
                    ]),
                Section::make(__('inpost::settings.sections.sender'))
                    ->description(__('inpost::settings.help.sender'))
                    ->columns(2)
                    ->schema($this->addressFields('sender', InPostSettings::SENDER_FIELDS)),
                Section::make(__('inpost::settings.sections.pickup'))
                    ->description(__('inpost::settings.help.pickup'))
                    ->columns(2)
                    ->schema($this->addressFields('pickup', InPostSettings::PICKUP_FIELDS)),
                Section::make(__('inpost::settings.sections.order_status'))
                    ->schema([
                        Toggle::make('order_status_sync')
                            ->label(__('inpost::settings.fields.order_status_sync'))
                            ->hint(fn (): string => $this->sourceHint('order_status_sync'))
                            ->helperText(__('inpost::settings.help.order_status_sync'))
                            ->inline(false),
                    ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')
                            ->label(__('inpost::settings.save'))
                            ->submit('save'),
                    ]),
                ]),
        ]);
    }

    public function save(): void
    {
        abort_unless(self::canAccess(), 403);

        $data = $this->form->getState();
        $values = [
            InPostSettings::SENDING_METHOD => self::string($data['sending_method'] ?? null),
            InPostSettings::DROPOFF_POINT => strtoupper(self::string($data['dropoff_point'] ?? null)),
            InPostSettings::PARCEL_TEMPLATE => self::string($data['parcel_template'] ?? null),
            InPostSettings::LABEL_FORMAT => self::string($data['label_format'] ?? null),
            InPostSettings::LABEL_TYPE => self::string($data['label_type'] ?? null),
            InPostSettings::INSURANCE_AMOUNT => self::minor($data['insurance_amount'] ?? null),
            InPostSettings::COD_ENABLED => ($data['cod_enabled'] ?? false) ? '1' : '0',
            InPostSettings::COD_MAX_AMOUNT => self::minor($data['cod_max_amount'] ?? null),
            OrderStatusSyncSetting::KEY => ($data['order_status_sync'] ?? false) ? '1' : '0',
        ];

        foreach (InPostSettings::SENDER_FIELDS as $field) {
            $values[InPostSettings::SENDER_PREFIX.$field] = self::string($data['sender_'.$field] ?? null);
        }

        foreach (InPostSettings::PICKUP_FIELDS as $field) {
            $values[InPostSettings::PICKUP_PREFIX.$field] = self::string($data['pickup_'.$field] ?? null);
        }

        $names = [];

        foreach (array_keys($values) as $key) {
            $names[$key] = 'InPost: '.str_replace(['inpost.', '_'], ['', ' '], $key);
        }

        app(InPostSettings::class)->save($values, $names);

        Notification::make()->title(__('inpost::settings.saved'))->success()->send();
    }

    /**
     * "Default" while the field's setting has no stored row (the config or .env default
     * applies), "Set on this page" otherwise. save() stores nothing for an empty value or one
     * equal to the default, so such a field shows "Default" again after saving.
     */
    public function sourceHint(string $field): string
    {
        $key = self::settingKeys()[$field] ?? null;

        return $key !== null && app(InPostSettings::class)->stored($key) !== null
            ? __('inpost::settings.hint.stored')
            : __('inpost::settings.hint.default');
    }

    /**
     * Form field => system_settings key.
     *
     * @return array<string, string>
     */
    private static function settingKeys(): array
    {
        $keys = [
            'sending_method' => InPostSettings::SENDING_METHOD,
            'dropoff_point' => InPostSettings::DROPOFF_POINT,
            'parcel_template' => InPostSettings::PARCEL_TEMPLATE,
            'insurance_amount' => InPostSettings::INSURANCE_AMOUNT,
            'label_format' => InPostSettings::LABEL_FORMAT,
            'label_type' => InPostSettings::LABEL_TYPE,
            'cod_enabled' => InPostSettings::COD_ENABLED,
            'cod_max_amount' => InPostSettings::COD_MAX_AMOUNT,
            'order_status_sync' => OrderStatusSyncSetting::KEY,
        ];

        foreach (InPostSettings::SENDER_FIELDS as $field) {
            $keys['sender_'.$field] = InPostSettings::SENDER_PREFIX.$field;
        }

        foreach (InPostSettings::PICKUP_FIELDS as $field) {
            $keys['pickup_'.$field] = InPostSettings::PICKUP_PREFIX.$field;
        }

        return $keys;
    }

    /**
     * @param  list<string>  $fields
     * @return list<TextInput>
     */
    private function addressFields(string $prefix, array $fields): array
    {
        $inputs = [];

        foreach ($fields as $field) {
            $input = TextInput::make($prefix.'_'.$field)
                ->label(__('inpost::settings.fields.'.$field))
                ->hint(fn (): string => $this->sourceHint($prefix.'_'.$field))
                ->maxLength(255);

            $input = match ($field) {
                'postcode' => $input->regex(InPostSettings::POSTCODE_PATTERN)->placeholder('00-001')->validationMessages(['regex' => __('inpost::settings.validation.postcode')]),
                'phone' => $input->tel()->regex(InPostSettings::PHONE_PATTERN)->placeholder('600 700 800')->validationMessages(['regex' => __('inpost::settings.validation.phone')]),
                'email' => $input->email(),
                default => $input,
            };

            $inputs[] = $input;
        }

        return $inputs;
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private static function minor(mixed $value): string
    {
        if (is_string($value)) {
            $value = str_replace([' ', ','], ['', '.'], trim($value));
        }

        if (!is_numeric($value) || (float) $value <= 0) {
            return '';
        }

        return (string) (int) round(((float) $value) * 100);
    }

    private static function major(?int $minor): ?string
    {
        return $minor === null ? null : number_format($minor / 100, 2, '.', '');
    }
}
