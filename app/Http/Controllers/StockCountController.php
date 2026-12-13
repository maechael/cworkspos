<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use App\Models\StockCount;
use App\Services\Inventory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StockCountController extends Controller
{
    public function index(Request $request)
    {
        $counts = StockCount::with('user')->withCount('items')
            ->withSum('items as net_variance', 'variance')
            ->latest()->paginate(25);

        $categories = $request->user()->canSetAllStock() ? Category::orderBy('name')->get(['id', 'name']) : collect();

        return view('stock-counts.index', compact('counts', 'categories'));
    }

    /** Counting screen (React). */
    public function create()
    {
        return view('stock-counts.create');
    }

    public function store(Request $request, Inventory $inventory)
    {
        $data = $request->validate([
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|distinct|exists:products,id',
            'items.*.counted_qty' => 'required|numeric|min:0',
        ]);

        $count = DB::transaction(function () use ($data, $inventory, $request) {
            $count = StockCount::create(['user_id' => $request->user()->id, 'notes' => $data['notes'] ?? null]);
            $reference = 'SC-'.str_pad((string) $count->id, 5, '0', STR_PAD_LEFT);

            foreach ($data['items'] as $item) {
                $product = Product::lockForUpdate()->findOrFail($item['product_id']);
                $this->setStock($inventory, $count, $reference, $product, (float) $item['counted_qty'], $request->user()->id);
            }

            return $count;
        });

        session()->flash('success', 'Stock count saved. Stock levels now match what was counted.');

        return response()->json(['id' => $count->id, 'url' => route('stock-counts.show', $count)], 201);
    }

    /**
     * "Set all stock": changes the stock of every active product (or one category's) to one number,
     * saved as a stock count so the change shows in Stock counts and Stock movements like any count.
     */
    public function setAll(Request $request, Inventory $inventory)
    {
        abort_unless($request->user()->canSetAllStock(), 403, 'The owner has not allowed this account to set all stock.');

        $data = $request->validate([
            'quantity' => 'required|numeric|min:0|max:1000000',
            'category_id' => 'nullable|integer|exists:categories,id',
            'notes' => 'nullable|string|max:500',
        ], [], ['quantity' => 'stock']);

        $qty = round((float) $data['quantity'], 3);
        $products = Product::with('unit')->where('is_active', true)
            ->when($data['category_id'] ?? null, fn ($q, $id) => $q->where('category_id', $id))
            ->orderBy('id');

        // Products sold by the piece can't hold half a piece
        if (floor($qty) != $qty && (clone $products)->whereHas('unit', fn ($q) => $q->where('allows_decimal', false))->exists()) {
            return back()->withInput()->with('error', 'Use a whole number: some of these products are sold by the piece. To set a decimal amount, pick a category sold by weight.');
        }
        if (! (clone $products)->exists()) {
            return back()->withInput()->with('error', 'There are no active products to change.');
        }

        @set_time_limit(600);
        $scope = isset($data['category_id']) ? Category::find($data['category_id'])->name : 'all products';
        $notes = trim('Set all stock to '.qty($qty)." ({$scope}). ".($data['notes'] ?? ''));

        [$count, $changed, $same] = DB::transaction(function () use ($products, $inventory, $request, $qty, $notes) {
            $count = StockCount::create(['user_id' => $request->user()->id, 'notes' => $notes]);
            $reference = 'SC-'.str_pad((string) $count->id, 5, '0', STR_PAD_LEFT);
            $changed = $same = 0;

            $products->lockForUpdate()->chunkById(500, function ($chunk) use ($inventory, $count, $reference, $qty, $request, &$changed, &$same) {
                foreach ($chunk as $product) {
                    if (round((float) $product->stock, 3) == $qty) {
                        $same++;

                        continue;
                    }
                    $this->setStock($inventory, $count, $reference, $product, $qty, $request->user()->id);
                    $changed++;
                }
            });

            return [$count, $changed, $same];
        });

        if ($changed === 0) {
            $count->delete();

            return back()->with('success', "Every product was already at ".qty($qty).". Nothing changed.");
        }

        return redirect()->route('stock-counts.show', $count)->with('success',
            "Stock set to ".qty($qty)." for {$changed} product".($changed === 1 ? '' : 's').'.'
            .($same ? " {$same} already had that stock." : ''));
    }

    /** Records one product's counted stock and moves its stock, lots and ledger to match. */
    private function setStock(Inventory $inventory, StockCount $count, string $reference, Product $product, float $counted, int $userId): void
    {
        $system = (float) $product->stock;
        $counted = round($counted, 3);
        $inventory->assertQuantity($product, $counted);
        $variance = round($counted - $system, 3);

        $count->items()->create([
            'product_id' => $product->id,
            'system_qty' => $system,
            'counted_qty' => $counted,
            'variance' => $variance,
        ]);

        if ($variance < 0) {
            $inventory->consumeLots($product, -$variance);
        } elseif ($variance > 0) {
            $inventory->restoreLots($product, $variance);
        }
        if ($variance != 0) {
            $inventory->move($product, $variance, 'count', $reference, $userId);
        }
    }

    public function show(StockCount $stockCount)
    {
        $stockCount->load('items.product.unit', 'user');

        return view('stock-counts.show', ['count' => $stockCount]);
    }
}
