<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\DeliveryItem;
use App\Models\Product;
use App\Models\StockCount;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * "Set all stock" on the Stock count page, and the per-account permission the owner gives or takes away.
 *   PowerShell: $env:DB_CONNECTION='sqlite'; $env:DB_DATABASE=':memory:'; php vendor/bin/phpunit tests/Feature/SetAllStockTest.php
 */
class SetAllStockTest extends TestCase
{
    private User $owner;

    private User $stock;

    private Unit $piece;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Needs DB_CONNECTION=sqlite and DB_DATABASE=:memory:');
        }
        $this->artisan('migrate');

        $this->piece = Unit::create(['name' => 'Piece', 'abbreviation' => 'pc', 'allows_decimal' => false]);
        $this->owner = User::create(['name' => 'Owner', 'username' => 'owner', 'role' => 'admin', 'is_active' => true, 'password' => 'secret123']);
        $this->owner->forceFill(['can_set_all_stock' => true])->save();
        $this->stock = User::create(['name' => 'Joy Stock', 'username' => 'joy', 'role' => 'inventory', 'is_active' => true, 'password' => 'secret123']);
    }

    private function product(string $name, float $stock, ?Category $category = null, bool $active = true): Product
    {
        return Product::create([
            'barcode' => (string) random_int(10000000, 99999999), 'name' => $name, 'unit_id' => $this->piece->id,
            'category_id' => $category?->id, 'cost_price' => 10, 'selling_price' => 15, 'stock' => $stock,
            'reorder_level' => 0, 'is_active' => $active,
        ]);
    }

    public function test_owner_sets_every_active_product_to_one_number(): void
    {
        $a = $this->product('Coffee', 3);
        $b = $this->product('Sugar', 250);
        $c = $this->product('Salt', 100);
        $old = $this->product('Old item', 7, null, false);

        $this->actingAs($this->owner)->get(route('stock-counts.index'))->assertOk()->assertSee('Set all stock to one number');

        $response = $this->post(route('stock-counts.set-all'), ['quantity' => 100, 'notes' => 'Opening stock']);
        $count = StockCount::latest('id')->first();
        $response->assertRedirect(route('stock-counts.show', $count))
            ->assertSessionHas('success', 'Stock set to 100 for 2 products. 1 already had that stock.');

        $this->assertSame([100.0, 100.0, 100.0, 7.0], [(float) $a->fresh()->stock, (float) $b->fresh()->stock, (float) $c->fresh()->stock, (float) $old->fresh()->stock]);
        $this->assertStringContainsString('Set all stock to 100 (all products). Opening stock', $count->notes);
        $this->assertSame(2, $count->items()->count());
        $this->assertEquals(97, StockMovement::where('product_id', $a->id)->value('quantity'));
        $this->assertEquals(-150, StockMovement::where('product_id', $b->id)->value('quantity'));
        $this->assertSame('SC-'.str_pad((string) $count->id, 5, '0', STR_PAD_LEFT), StockMovement::where('product_id', $b->id)->value('reference'));
    }

    public function test_lowering_stock_takes_it_out_of_delivery_lots_too(): void
    {
        $p = $this->product('Noodles', 40);
        $delivery = \App\Models\Delivery::create(['user_id' => $this->owner->id, 'received_at' => now()]);
        $lot = DeliveryItem::create(['delivery_id' => $delivery->id, 'product_id' => $p->id, 'quantity' => 40, 'remaining_qty' => 40, 'unit_cost' => 10]);

        $this->actingAs($this->owner)->post(route('stock-counts.set-all'), ['quantity' => 25])->assertRedirect();

        $this->assertEquals(25, $p->fresh()->stock);
        $this->assertEquals(25, $lot->fresh()->remaining_qty);
    }

    public function test_one_category_only(): void
    {
        $drinks = Category::create(['name' => 'Drinks']);
        $cola = $this->product('Cola', 5, $drinks);
        $rice = $this->product('Rice', 5);

        $this->actingAs($this->owner)->post(route('stock-counts.set-all'), ['quantity' => 12, 'category_id' => $drinks->id])->assertRedirect();

        $this->assertEquals(12, $cola->fresh()->stock);
        $this->assertEquals(5, $rice->fresh()->stock);
        $this->assertStringContainsString('(Drinks)', StockCount::latest('id')->value('notes'));
    }

    public function test_half_a_piece_is_refused_and_nothing_changes(): void
    {
        $p = $this->product('Soap', 5);

        $this->actingAs($this->owner)->from(route('stock-counts.index'))
            ->post(route('stock-counts.set-all'), ['quantity' => 2.5])
            ->assertRedirect(route('stock-counts.index'))->assertSessionHas('error');

        $this->assertEquals(5, $p->fresh()->stock);
        $this->assertSame(0, StockCount::count());
    }

    public function test_nothing_to_change_leaves_no_empty_count(): void
    {
        $this->product('Soap', 100);

        $this->actingAs($this->owner)->from(route('stock-counts.index'))
            ->post(route('stock-counts.set-all'), ['quantity' => 100])
            ->assertSessionHas('success', 'Every product was already at 100. Nothing changed.');
        $this->assertSame(0, StockCount::count());
    }

    public function test_staff_need_the_owner_to_give_the_permission_and_it_can_be_taken_away(): void
    {
        $p = $this->product('Soap', 5);

        // Not given yet: no button, and the request is refused
        $this->actingAs($this->stock)->get(route('stock-counts.index'))->assertOk()->assertDontSee('Set all stock to one number');
        $this->post(route('stock-counts.set-all'), ['quantity' => 100])->assertForbidden();

        // The owner ticks "Set all stock" for Joy on User accounts
        $form = ['name' => 'Joy Stock', 'username' => 'joy', 'role' => 'inventory', 'is_active' => '1'];
        $this->actingAs($this->owner)->get(route('users.index'))->assertOk()->assertSee('Set all stock');
        $this->put(route('users.update', $this->stock), $form + ['can_set_all_stock' => '1'])->assertRedirect();
        $this->assertTrue($this->stock->fresh()->canSetAllStock());

        $this->actingAs($this->stock->fresh())->post(route('stock-counts.set-all'), ['quantity' => 100])->assertRedirect();
        $this->assertEquals(100, $p->fresh()->stock);

        // And unticks it again
        $this->actingAs($this->owner)->put(route('users.update', $this->stock), $form)->assertRedirect();
        $this->assertFalse($this->stock->fresh()->canSetAllStock());
        $this->actingAs($this->stock->fresh())->post(route('stock-counts.set-all'), ['quantity' => 1])->assertForbidden();
        $this->assertEquals(100, $p->fresh()->stock);
    }

    public function test_the_owner_can_take_it_from_another_owner_and_new_owners_start_with_it(): void
    {
        $this->actingAs($this->owner)->post(route('users.store'), ['name' => 'Partner', 'username' => 'partner', 'role' => 'admin', 'password' => 'secret123'])->assertRedirect();
        $partner = User::where('username', 'partner')->first();
        $this->assertTrue($partner->canSetAllStock());

        $this->put(route('users.update', $partner), ['name' => 'Partner', 'username' => 'partner', 'role' => 'admin', 'is_active' => '1'])->assertRedirect();
        $this->assertFalse($partner->fresh()->canSetAllStock());
        $this->actingAs($partner->fresh())->post(route('stock-counts.set-all'), ['quantity' => 1])->assertForbidden();

        // Cashiers never have stock access, ticked or not
        $this->actingAs($this->owner)->post(route('users.store'), ['name' => 'Kim', 'username' => 'kim', 'role' => 'cashier', 'password' => 'secret123']);
        $kim = User::where('username', 'kim')->first();
        $this->put(route('users.update', $kim), ['name' => 'Kim', 'username' => 'kim', 'role' => 'cashier', 'is_active' => '1', 'can_set_all_stock' => '1']);
        $this->assertFalse($kim->fresh()->canSetAllStock());
    }
}
