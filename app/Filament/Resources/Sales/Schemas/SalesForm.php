<?php

namespace App\Filament\Resources\Sales\Schemas;

use App\Models\Cashbox;
use App\Models\Item;

use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class SalesForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('erp.resources.sale'))
                    ->schema([
                        Checkbox::make('is_new_customer')
                            ->label(__('erp.fields.new_customer'))
                            ->default(false)
                            ->live()
                            ->columnSpanFull(),

                        Select::make('customer_id')
                            ->label(__('erp.resources.customer'))
                            ->relationship('customer', 'name')
                            ->searchable()
                            ->preload()
                            ->visible(fn ($get): bool => ! (bool) $get('is_new_customer'))
                            ->required(fn ($get): bool => ! (bool) $get('is_new_customer')),

                        TextInput::make('new_customer_name')
                            ->label(__('erp.fields.name').' ('.__('erp.resources.customer').')')
                            ->visible(fn ($get): bool => (bool) $get('is_new_customer'))
                            ->required(fn ($get): bool => (bool) $get('is_new_customer'))
                            ->maxLength(150),

                        TextInput::make('new_customer_phone')
                            ->label(__('erp.fields.phone'))
                            ->tel()
                            ->visible(fn ($get): bool => (bool) $get('is_new_customer'))
                            ->required(fn ($get): bool => (bool) $get('is_new_customer'))
                            ->maxLength(30),

                        Checkbox::make('is_historical')
                            ->label(__('erp.fields.historical_invoice'))
                            ->helperText(__('erp.fields.historical_invoice_help'))
                            ->default(false)
                            ->live()
                            ->visible(fn (string $operation): bool => $operation === 'create' && config('erp.historical_invoices')),

                        DatePicker::make('issue_date')
                            ->label(__('erp.fields.issue_date'))
                            ->maxDate(now())
                            ->visible(fn ($get, string $operation): bool => $operation === 'create' && (bool) $get('is_historical'))
                            ->required(fn ($get): bool => (bool) $get('is_historical')),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),

                Section::make(__('erp.resources.items'))
                    ->schema([
                        Repeater::make('items')
                            ->relationship('items')
                            ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => self::fillLineDefaults($data))
                            ->mutateRelationshipDataBeforeSaveUsing(fn (array $data): array => self::fillLineDefaults($data))
                            ->schema([
                                Select::make('item_id')
                                    ->label(__('erp.resources.item'))
                                    ->options(fn () => \App\Models\Item::pluck('name', 'id'))
                                    ->searchable()
                                    ->preload()
                                    ->required()
                                    ->live()
                                    ->afterStateUpdated(function ($state, $get, $set) {
                                        if ($state) {
                                            $item = Item::with('measurementUnit.details')->find($state);
                                            if ($item && $item->measurementUnit) {
                                                $defaultDetail = $item->measurementUnit->details->where('is_default', true)->first();
                                                if ($defaultDetail) {
                                                    $set('measurement_unit_detail_id', $defaultDetail->id);
                                                }
                                            }
                                        }
                                        self::updateTotals($get, $set);
                                    })
                                    ->columnSpan(2),

                                Select::make('warehouse_id')
                                    ->label(__('erp.resources.warehouse'))
                                    ->options(fn () => \App\Models\Warehouse::pluck('name', 'id'))
                                    ->searchable()
                                    ->preload()
                                    ->required(),

                                Select::make('measurement_unit_detail_id')
                                    ->label(__('erp.resources.unit'))
                                    ->options(function ($get) {
                                        $itemId = $get('item_id');
                                        if (! $itemId) {
                                            return \App\Models\MeasurementUnitDetail::pluck('name', 'id');
                                        }

                                        $item = Item::with('measurementUnit.details')->find($itemId);
                                        if (! $item || ! $item->measurementUnit) {
                                            return \App\Models\MeasurementUnitDetail::pluck('name', 'id');
                                        }

                                        return $item->measurementUnit->details->pluck('name', 'id');
                                    })
                                    ->searchable()
                                    ->preload()
                                    ->required(),

                                TextInput::make('quantity')
                                    ->label(__('erp.fields.quantity'))
                                    ->numeric()
                                    ->default(1)
                                    ->required()
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function ($state, $get, $set) {
                                        $price = (float) ($get('unit_price') ?? 0);
                                        $set('line_total', number_format((float) $state * $price, 2, '.', ''));
                                        self::updateTotals($get, $set);
                                    }),

                                TextInput::make('unit_price')
                                    ->label(__('erp.fields.unit_cost'))
                                    ->numeric()
                                    ->prefix('EGP')
                                    ->required()
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function ($state, $get, $set) {
                                        $qty = (float) ($get('quantity') ?? 0);
                                        $set('line_total', number_format($qty * (float) $state, 2, '.', ''));
                                        self::updateTotals($get, $set);
                                    }),

                                TextInput::make('line_total')
                                    ->label(__('erp.fields.total_amount'))
                                    ->numeric()
                                    ->prefix('EGP')
                                    ->readOnly(),
                            ])
                            ->columns(4)
                            ->defaultItems(1)
                            ->live()
                            ->afterStateUpdated(fn ($get, $set) => self::updateTotals($get, $set))
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull(),

                Section::make(__('erp.fields.payment'))
                    ->schema([
                        Select::make('cashbox_id')
                            ->label(__('erp.resources.cashbox'))
                            ->relationship('cashbox', 'name', fn ($query) => $query->where('is_active', true))
                            ->default(fn () => Cashbox::where('is_active', true)->orderBy('id')->value('id'))
                            ->searchable()
                            ->preload()
                            ->required(fn ($get): bool => (float) $get('paid_amount') > 0),

                        TextInput::make('total_amount')
                            ->label(__('erp.fields.total_amount'))
                            ->numeric()
                            ->prefix('EGP')
                            ->default(0.00)
                            ->readOnly(),

                        Checkbox::make('is_paid')
                            ->label(__('erp.fields.paid_in_full'))
                            ->default(true)
                            ->live()
                            ->dehydrated(false)
                            ->afterStateUpdated(function ($state, $get, $set) {
                                if ($state) {
                                    $set('paid_amount', $get('total_amount'));
                                }
                            }),

                        TextInput::make('paid_amount')
                            ->label(__('erp.fields.paid_amount'))
                            ->numeric()
                            ->prefix('EGP')
                            ->default(0.00)
                            ->readOnly(fn ($get): bool => (bool) $get('is_paid'))
                            ->live(onBlur: true),

                        Textarea::make('notes')
                            ->label(__('erp.fields.description'))
                            ->columnSpanFull(),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
            ]);
    }

    public static function updateTotals($get, $set): void
    {
        $items = $get('items') ?? [];
        $total = 0.0;

        foreach ($items as $item) {
            $qty = (float) ($item['quantity'] ?? 0);
            $price = (float) ($item['unit_price'] ?? 0);
            $total += ($qty * $price);
        }

        $formattedTotal = number_format($total, 2, '.', '');
        $set('total_amount', $formattedTotal);

        if ((bool) $get('is_paid')) {
            $set('paid_amount', $formattedTotal);
        }
    }

    /**
     * Placeholder values for the NOT NULL line columns; the page recalculates them after saving.
     */
    public static function fillLineDefaults(array $data): array
    {
        $qty = (float) ($data['quantity'] ?? 0);
        $price = (float) ($data['unit_price'] ?? 0);
        $data['line_total'] = $qty * $price;
        $data['conversion_factor'] = $data['conversion_factor'] ?? 1.0;
        $data['base_quantity'] = $qty * (float) $data['conversion_factor'];
        $data['base_unit_cost'] = $data['base_unit_cost'] ?? 0.0;
        $data['line_cogs'] = $data['line_cogs'] ?? 0.0;
        $data['line_profit'] = $data['line_profit'] ?? 0.0;

        return $data;
    }
}
