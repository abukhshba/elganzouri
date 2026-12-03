<?php

namespace Tests\Feature;

use App\Actions\Inventory\PostOpeningBalanceAction;
use App\Filament\Resources\Purchases\Pages\CreatePurchase;
use App\Filament\Resources\Sales\Pages\CreateSale;
use App\Models\Cashbox;
use App\Models\Category;
use App\Models\Customer;
use App\Models\InventoryTransaction;
use App\Models\Item;
use App\Models\ItemInventory;
use App\Models\MeasurementUnit;
use App\Models\MeasurementUnitDetail;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Old paper invoices entered after go-live: money and history are recorded, stock (already counted) is untouched.
 */
class HistoricalInvoicesTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Warehouse $warehouse;

    protected Cashbox $cashbox;

    protected Item $item;

    protected MeasurementUnitDetail $piece;

    protected Supplier $supplier;

    protected Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        config(['erp.historical_invoices' => true]);

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $unitGroup = MeasurementUnit::create(['name' => 'Packaging', 'slug' => 'packaging']);
        $this->piece = MeasurementUnitDetail::create(['measurement_unit_id' => $unitGroup->id, 'name' => 'Piece', 'unit_type' => 'numbers', 'is_default' => true, 'value' => 1]);
        $category = Category::create(['name' => 'Glassware', 'slug' => 'glassware']);
        $this->warehouse = Warehouse::create(['name' => 'Main WH', 'code' => 'WH-M']);
        $this->cashbox = Cashbox::create(['name' => 'Main Cashbox', 'current_balance' => 5000.0]);
        $this->item = Item::create(['category_id' => $category->id, 'measurement_unit_id' => $unitGroup->id, 'sku' => 'CUP-01', 'name' => 'Cup']);
        $this->supplier = Supplier::create(['name' => 'Vendor', 'balance' => 0.0]);
        $this->customer = Customer::create(['name' => 'Customer', 'balance' => 0.0]);

        // Today's counted stock: 50 pieces @ 8
        app(PostOpeningBalanceAction::class)->execute($this->warehouse->id, now()->toDateString(), [
            ['item_id' => $this->item->id, 'measurement_unit_detail_id' => $this->piece->id, 'quantity' => 50, 'unit_cost' => 8],
        ], $this->user->id);
    }

    protected function stock(): ItemInventory
    {
        return ItemInventory::where('item_id', $this->item->id)->where('warehouse_id', $this->warehouse->id)->first();
    }

    protected function createPurchase(bool $historical): Purchase
    {
        $undoRepeaterFake = Repeater::fake();

        Livewire::test(CreatePurchase::class)
            ->fillForm([
                'supplier_id' => $this->supplier->id,
                'warehouse_id' => $this->warehouse->id,
                'cashbox_id' => $this->cashbox->id,
                'issue_date' => now()->subMonths(2)->toDateString(),
                'is_historical' => $historical,
                'paid_amount' => 400,
                'items' => [
                    ['item_id' => $this->item->id, 'measurement_unit_detail_id' => $this->piece->id, 'quantity' => 100, 'unit_price' => 10],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $undoRepeaterFake();

        return Purchase::latest('id')->first();
    }

    protected function createSale(bool $historical, float $quantity = 80): Sale
    {
        $undoRepeaterFake = Repeater::fake();

        Livewire::test(CreateSale::class)
            ->fillForm([
                'customer_id' => $this->customer->id,
                'cashbox_id' => $this->cashbox->id,
                'is_historical' => $historical,
                'issue_date' => now()->subMonth()->toDateString(),
                'is_paid' => false,
                'paid_amount' => 300,
                'items' => [
                    ['item_id' => $this->item->id, 'warehouse_id' => $this->warehouse->id, 'measurement_unit_detail_id' => $this->piece->id, 'quantity' => $quantity, 'unit_price' => 15],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $undoRepeaterFake();

        return Sale::latest('id')->first();
    }

    public function test_historical_purchase_records_money_but_not_stock(): void
    {
        $purchase = $this->createPurchase(historical: true);

        $this->assertTrue($purchase->is_historical);
        $this->assertSame(now()->subMonths(2)->toDateString(), $purchase->issue_date->toDateString());
        $this->assertEqualsWithDelta(50.0, (float) $this->stock()->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(8.0, (float) $this->stock()->average_cost, 0.0001);
        $this->assertSame(0, InventoryTransaction::where('reference_type', Purchase::class)->count());

        $this->assertEqualsWithDelta(600.0, (float) $this->supplier->fresh()->balance, 0.0001);
        $this->assertEqualsWithDelta(4600.0, (float) $this->cashbox->fresh()->current_balance, 0.0001);
    }

    public function test_historical_sale_records_money_and_profit_but_not_stock(): void
    {
        // 80 pieces is more than the 50 in stock: allowed because no stock leaves
        $sale = $this->createSale(historical: true, quantity: 80);

        $this->assertTrue($sale->is_historical);
        $this->assertSame(now()->subMonth()->toDateString(), $sale->issue_date->toDateString());
        $this->assertEqualsWithDelta(50.0, (float) $this->stock()->current_quantity, 0.0001);
        $this->assertSame(0, InventoryTransaction::where('reference_type', Sale::class)->count());

        // Profit uses the current average cost (8): 80 x 15 = 1200 revenue, 640 cost
        $this->assertEqualsWithDelta(640.0, (float) $sale->total_cogs, 0.0001);
        $this->assertEqualsWithDelta(560.0, (float) $sale->total_profit, 0.0001);

        $this->assertEqualsWithDelta(900.0, (float) $this->customer->fresh()->balance, 0.0001);
        $this->assertEqualsWithDelta(5300.0, (float) $this->cashbox->fresh()->current_balance, 0.0001);
    }

    public function test_normal_invoices_still_move_stock_and_ignore_custom_sale_date(): void
    {
        $this->createPurchase(historical: false);
        $sale = $this->createSale(historical: false, quantity: 30);

        $this->assertFalse($sale->is_historical);
        $this->assertSame(now()->toDateString(), $sale->issue_date->toDateString());
        $this->assertEqualsWithDelta(120.0, (float) $this->stock()->current_quantity, 0.0001);
    }

    public function test_flag_is_ignored_when_the_feature_is_turned_off(): void
    {
        config(['erp.historical_invoices' => false]);

        $purchase = $this->createPurchase(historical: true);

        $this->assertFalse($purchase->is_historical);
        $this->assertEqualsWithDelta(150.0, (float) $this->stock()->current_quantity, 0.0001);
    }
}
