<?php

namespace Tests\Feature;

use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Services\Inventory;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Run with a throwaway database, because phpunit.xml doesn't set one:
 *   PowerShell: $env:DB_CONNECTION='sqlite'; $env:DB_DATABASE=':memory:'; php vendor/bin/phpunit tests/Feature/DeliveryEditTest.php
 */
class DeliveryEditTest extends TestCase
{
    private User $admin;

    private Product $coffee;

    private Product $sugar;

    private Delivery $delivery;

    private DeliveryItem $line;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Needs DB_CONNECTION=sqlite and DB_DATABASE=:memory:');
        }

        $this->artisan('migrate');
        $this->admin = User::create(['name' => 'Owner', 'username' => 'owner', 'role' => 'admin', 'is_active' => true, 'password' => 'secret123']);
        $piece = Unit::firstOrCreate(['name' => 'Piece'], ['abbreviation' => 'pc', 'allows_decimal' => false]);
        $this->coffee = Product::create(['barcode' => '4800000000017', 'name' => '3 in 1 Coffee', 'unit_id' => $piece->id, 'cost_price' => 10, 'selling_price' => 12, 'stock' => 0, 'is_active' => true]);
        $this->sugar = Product::create(['barcode' => '4800000000024', 'name' => 'Sugar 1kg', 'unit_id' => $piece->id, 'cost_price' => 50, 'selling_price' => 60, 'stock' => 0, 'is_active' => true]);
        $this->actingAs($this->admin);

        [$this->delivery, $this->line] = $this->received($this->coffee, 60, 10, now()->toDateString());
    }

    private function received(Product $product, float $qty, float $cost, string $date): array
    {
        return DB::transaction(function () use ($product, $qty, $cost, $date) {
            $delivery = Delivery::create(['received_at' => $date, 'user_id' => $this->admin->id, 'total_cost' => $qty * $cost]);
            app(Inventory::class)->receive($delivery, $product->fresh(), ['quantity' => $qty, 'unit_cost' => $cost], $this->admin->id);

            return [$delivery, $delivery->items()->first()];
        });
    }

    private function save(array $items, array $header = [])
    {
        return $this->putJson(route('deliveries.update', $this->delivery), [
            'supplier_id' => null,
            'reference_no' => null,
            'received_at' => now()->toDateString(),
            'notes' => null,
            ...$header,
            'items' => $items,
        ]);
    }

    private function coffeeLine(array $changes = []): array
    {
        return ['id' => $this->line->id, 'product_id' => $this->coffee->id, 'quantity' => 60, 'unit_cost' => 10, ...$changes];
    }

    public function test_the_edit_page_opens_with_the_lines(): void
    {
        $this->get(route('deliveries.edit', $this->delivery))->assertOk()->assertSee('3 in 1 Coffee');
    }

    public function test_supplier_and_invoice_number_can_be_fixed(): void
    {
        $supplier = Supplier::create(['name' => 'Acme Trading']);

        $this->save([$this->coffeeLine()], ['supplier_id' => $supplier->id, 'reference_no' => 'SI-0042', 'notes' => 'late'])->assertOk();

        $this->delivery->refresh();
        $this->assertSame($supplier->id, $this->delivery->supplier_id);
        $this->assertSame('SI-0042', $this->delivery->reference_no);
        $this->assertEquals(60, $this->coffee->fresh()->stock);
    }

    public function test_changing_a_quantity_moves_stock_by_the_difference(): void
    {
        $this->save([$this->coffeeLine(['quantity' => 48])])->assertOk();

        $this->assertEquals(48, $this->coffee->fresh()->stock);
        $this->assertEquals(48, $this->line->fresh()->remaining_qty);
        $this->assertEquals(480, $this->delivery->fresh()->total_cost);
        $this->assertDatabaseHas('stock_movements', ['product_id' => $this->coffee->id, 'quantity' => -12, 'reference' => 'DR-'.str_pad($this->delivery->id, 5, '0', STR_PAD_LEFT).' corrected']);
    }

    public function test_a_quantity_cannot_go_below_what_was_sold(): void
    {
        DB::transaction(fn () => app(Inventory::class)->consumeLots($this->coffee, 50));

        $this->save([$this->coffeeLine(['quantity' => 40])])->assertStatus(422)->assertJsonValidationErrors('items');
        $this->assertEquals(60, $this->line->fresh()->quantity);

        $this->save([$this->coffeeLine(['quantity' => 50])])->assertOk();
        $this->assertEquals(0, $this->line->fresh()->remaining_qty);
    }

    public function test_lines_can_be_added_and_removed(): void
    {
        $this->save([['product_id' => $this->sugar->id, 'quantity' => 5, 'unit_cost' => 52]])->assertOk();

        $this->assertNull(DeliveryItem::find($this->line->id));
        $this->assertEquals(0, $this->coffee->fresh()->stock);
        $this->assertEquals(5, $this->sugar->fresh()->stock);
        $this->assertEquals(52, $this->sugar->fresh()->cost_price);
        $this->assertEquals(260, $this->delivery->fresh()->total_cost);
    }

    public function test_a_line_with_sales_cannot_be_removed(): void
    {
        DB::transaction(fn () => app(Inventory::class)->consumeLots($this->coffee, 1));

        $this->save([['product_id' => $this->sugar->id, 'quantity' => 5, 'unit_cost' => 52]])->assertStatus(422);
        $this->assertNotNull(DeliveryItem::find($this->line->id));
        $this->assertEquals(0, $this->sugar->fresh()->stock);
    }

    public function test_a_new_cost_updates_the_product_only_from_its_latest_delivery(): void
    {
        $this->save([$this->coffeeLine(['unit_cost' => 11])])->assertOk();
        $this->assertEquals(11, $this->coffee->fresh()->cost_price);

        // A newer delivery at 13: fixing the older one leaves the cost at 13
        $this->received($this->coffee, 10, 13, now()->addDay()->toDateString());
        $this->save([$this->coffeeLine(['unit_cost' => 9])])->assertOk();
        $this->assertEquals(13, $this->coffee->fresh()->cost_price);
        $this->assertEquals(540, $this->delivery->fresh()->total_cost);
    }

    public function test_removing_the_latest_line_brings_back_the_older_cost(): void
    {
        [$newer] = $this->received($this->coffee, 10, 13, now()->addDay()->toDateString());
        $this->delivery = $newer;

        $this->save([['product_id' => $this->sugar->id, 'quantity' => 1, 'unit_cost' => 50]], ['received_at' => now()->addDay()->toDateString()])->assertOk();

        $this->assertEquals(10, $this->coffee->fresh()->cost_price);
        $this->assertEquals(60, $this->coffee->fresh()->stock);
    }

    public function test_a_line_from_another_delivery_is_refused(): void
    {
        [, $other] = $this->received($this->sugar, 3, 50, now()->toDateString());

        $this->save([$this->coffeeLine(), ['id' => $other->id, 'product_id' => $this->sugar->id, 'quantity' => 1, 'unit_cost' => 50]])->assertStatus(422);
        $this->assertEquals(3, $other->fresh()->quantity);
    }
}
