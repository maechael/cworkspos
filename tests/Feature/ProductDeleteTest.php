<?php

namespace Tests\Feature;

use App\Models\Delivery;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Services\Inventory;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Run with a throwaway database, because phpunit.xml doesn't set one:
 *   PowerShell: $env:DB_CONNECTION='sqlite'; $env:DB_DATABASE=':memory:'; php vendor/bin/phpunit tests/Feature/ProductDeleteTest.php
 */
class ProductDeleteTest extends TestCase
{
    private User $admin;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Needs DB_CONNECTION=sqlite and DB_DATABASE=:memory:');
        }

        $this->artisan('migrate');
        $this->admin = User::create(['name' => 'Owner', 'username' => 'owner', 'role' => 'admin', 'is_active' => true, 'password' => 'secret123']);
        $piece = Unit::firstOrCreate(['name' => 'Piece'], ['abbreviation' => 'pc', 'allows_decimal' => false]);
        $this->product = Product::create(['barcode' => '4800000000017', 'name' => "Mama's Sardines", 'unit_id' => $piece->id, 'cost_price' => 10, 'selling_price' => 12, 'stock' => 0, 'is_active' => true]);
        $this->actingAs($this->admin);
    }

    public function test_the_edit_page_has_a_delete_button(): void
    {
        $this->get(route('products.edit', $this->product))->assertOk()->assertSee('Delete product');
        $this->get(route('products.create'))->assertOk()->assertDontSee('Delete product');
    }

    public function test_a_product_added_by_mistake_is_deleted_with_its_barcodes_and_opening_stock(): void
    {
        $this->product->extraBarcodes()->create(['barcode' => '14800000000014', 'pieces' => 12]);
        DB::transaction(fn () => app(Inventory::class)->move($this->product, 5, 'opening', null, $this->admin->id));

        $this->delete(route('products.destroy', $this->product))->assertRedirect(route('products.index'))->assertSessionHas('success', "Deleted Mama's Sardines.");

        $this->assertNull(Product::find($this->product->id));
        $this->assertSame(0, DB::table('product_barcodes')->count());
        $this->assertSame(0, DB::table('stock_movements')->count());
    }

    public function test_a_product_with_history_is_only_deactivated(): void
    {
        DB::transaction(function () {
            $delivery = Delivery::create(['received_at' => now()->toDateString(), 'user_id' => $this->admin->id]);
            app(Inventory::class)->receive($delivery, $this->product, ['quantity' => 3, 'unit_cost' => 10], $this->admin->id);
        });

        $this->delete(route('products.destroy', $this->product))->assertSessionHas('success', fn ($text) => str_contains($text, 'deactivated instead of deleted, because it was received in a delivery'));

        $this->assertFalse($this->product->fresh()->is_active);
        $this->assertSame(1, DB::table('delivery_items')->count());
    }

    public function test_cashiers_cannot_delete(): void
    {
        $cashier = User::create(['name' => 'Till', 'username' => 'till', 'role' => 'cashier', 'is_active' => true, 'password' => 'secret123']);
        $this->actingAs($cashier)->delete(route('products.destroy', $this->product))->assertForbidden();
        $this->assertNotNull($this->product->fresh());
    }
}
