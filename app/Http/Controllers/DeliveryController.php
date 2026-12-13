<?php

namespace App\Http\Controllers;

use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\Product;
use App\Models\ReceiptName;
use App\Models\Supplier;
use App\Services\Inventory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeliveryController extends Controller
{
    public function index(Request $request)
    {
        $deliveries = Delivery::with('supplier', 'user')->withCount('items')
            ->when($request->supplier, fn ($q, $id) => $q->where('supplier_id', $id))
            ->latest('received_at')->latest('id')
            ->paginate(25)->withQueryString();

        return view('deliveries.index', [
            'deliveries' => $deliveries,
            'suppliers' => Supplier::orderBy('name')->get(),
        ]);
    }

    /** Receiving screen (React). */
    public function create()
    {
        return view('deliveries.create', [
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request, Inventory $inventory)
    {
        $data = $request->validate([
            'supplier_id' => 'nullable|exists:suppliers,id',
            'reference_no' => 'nullable|string|max:100',
            'received_at' => 'required|date',
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.unit_cost' => 'required|numeric|min:0',
            'items.*.expiry_date' => 'nullable|date',
            'items.*.selling_price' => 'nullable|numeric|min:0',
            // Lines read from a photo of the receipt
            'items.*.receipt' => 'nullable|array',
            'items.*.receipt.name' => 'nullable|string|max:190',
            'items.*.receipt.unit' => 'nullable|string|max:30',
            'items.*.receipt.pieces' => 'nullable|numeric|gt:0',
        ]);

        $delivery = DB::transaction(function () use ($data, $inventory, $request) {
            $delivery = Delivery::create([
                'supplier_id' => $data['supplier_id'] ?? null,
                'reference_no' => $data['reference_no'] ?? null,
                'received_at' => $data['received_at'],
                'notes' => $data['notes'] ?? null,
                'user_id' => $request->user()->id,
            ]);
            $total = 0;

            foreach ($data['items'] as $item) {
                $product = Product::lockForUpdate()->findOrFail($item['product_id']);
                $total += $inventory->receive($delivery, $product, $item, $request->user()->id);
            }

            $delivery->update(['total_cost' => round($total, 2)]);

            return $delivery;
        });

        // The delivery is already saved, so failing to remember its names must not look like a failed save
        rescue(fn () => ReceiptName::learn($delivery->supplier_id, $data['items']));

        session()->flash('success', 'Delivery received and stock updated.');

        return response()->json(['id' => $delivery->id, 'url' => route('deliveries.show', $delivery)], 201);
    }

    public function show(Delivery $delivery)
    {
        $delivery->load('items.product.unit', 'supplier', 'user');

        return view('deliveries.show', compact('delivery'));
    }

    /** The receiving screen again, filled in with this delivery, to fix the supplier, invoice/DR no., or the items. */
    public function edit(Delivery $delivery)
    {
        $delivery->load('items.product.unit', 'items.product.category');

        return view('deliveries.edit', ['delivery' => $delivery, 'props' => [
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'trackExpiry' => track_expiry(),
            'delivery' => [
                'id' => $delivery->id,
                'supplier_id' => $delivery->supplier_id ? (string) $delivery->supplier_id : '',
                'reference_no' => $delivery->reference_no ?? '',
                'received_at' => $delivery->received_at->format('Y-m-d'),
                'notes' => $delivery->notes ?? '',
                'lines' => $delivery->items->sortBy([['product_id', 'asc'], ['id', 'asc']])->values()->map(fn (DeliveryItem $item) => [
                    'id' => $item->id,
                    'product' => $item->product->toScanArray(),
                    'quantity' => (float) $item->quantity,
                    'unit_cost' => (float) $item->unit_cost,
                    'expiry_date' => $item->expiry_date?->format('Y-m-d') ?? '',
                    // Sold, or taken out by a count or adjustment: the line can't go below this
                    'used' => round((float) $item->quantity - (float) $item->remaining_qty, 3),
                ]),
            ],
        ]]);
    }

    /**
     * Saves a corrected delivery. Changed quantities, removed lines and added lines move the stock
     * by the difference, in the stock history as "DR-00012 corrected". A line can't go below what
     * has already been sold from it.
     */
    public function update(Request $request, Delivery $delivery, Inventory $inventory)
    {
        $data = $request->validate([
            'supplier_id' => 'nullable|exists:suppliers,id',
            'reference_no' => 'nullable|string|max:100',
            'received_at' => 'required|date',
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1',
            'items.*.id' => 'nullable|integer',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.unit_cost' => 'required|numeric|min:0',
            'items.*.expiry_date' => 'nullable|date',
            'items.*.selling_price' => 'nullable|numeric|min:0',
        ], [
            'items.required' => 'A delivery needs at least one item.',
        ]);

        DB::transaction(function () use ($data, $delivery, $inventory, $request) {
            $userId = $request->user()->id;
            $reference = 'DR-'.str_pad((string) $delivery->id, 5, '0', STR_PAD_LEFT).' corrected';
            $lines = DeliveryItem::with('product.unit')->where('delivery_id', $delivery->id)->lockForUpdate()->get()->keyBy('id');
            $keep = collect($data['items'])->pluck('id')->filter()->map(fn ($id) => (int) $id);
            $products = []; // product id => cost before this edit, for the products whose cost may change
            // Was this delivery each product's latest one before the edit? Then its cost follows the new latest line.
            $wasLatest = collect($data['items'])->pluck('product_id')->merge($lines->pluck('product_id'))->unique()
                ->mapWithKeys(fn ($id) => [$id => $this->latestLine((int) $id)?->delivery_id === $delivery->id]);

            $delivery->update([
                'supplier_id' => $data['supplier_id'] ?? null,
                'reference_no' => $data['reference_no'] ?? null,
                'received_at' => $data['received_at'],
                'notes' => $data['notes'] ?? null,
            ]);

            // Lines taken off the delivery
            foreach ($lines->except($keep->all()) as $line) {
                $used = round((float) $line->quantity - (float) $line->remaining_qty, 3);
                if ($used > 0) {
                    throw ValidationException::withMessages(['items' => qty($used)." {$line->product->unit->abbreviation} of {$line->product->name} from this delivery are already sold or taken out, so the line can't be removed. Lower it to ".qty($used).' instead.']);
                }
                $product = Product::lockForUpdate()->findOrFail($line->product_id);
                $products[$product->id] ??= (float) $product->cost_price;
                $line->delete();
                $inventory->move($product, -(float) $line->quantity, 'delivery', $reference, $userId);
            }

            foreach ($data['items'] as $item) {
                $product = Product::with('unit')->lockForUpdate()->findOrFail($item['product_id']);

                if (empty($item['id'])) {
                    $products[$product->id] ??= (float) $product->cost_price;
                    $inventory->receive($delivery, $product, $item, $userId, $reference);

                    continue;
                }

                $line = $lines->get((int) $item['id']);
                if (! $line || $line->product_id !== $product->id) {
                    throw ValidationException::withMessages(['items' => 'This delivery changed while you were editing it. Reload the page and try again.']);
                }

                $qty = round((float) $item['quantity'], 3);
                $inventory->assertQuantity($product, $qty);
                $used = round((float) $line->quantity - (float) $line->remaining_qty, 3);
                if ($qty < $used) {
                    throw ValidationException::withMessages(['items' => qty($used)." {$product->unit->abbreviation} of {$product->name} from this delivery are already sold or taken out, so it can't go below ".qty($used).'.']);
                }

                $change = round($qty - (float) $line->quantity, 3);
                if ((float) $line->unit_cost != (float) $item['unit_cost']) {
                    $products[$product->id] ??= (float) $product->cost_price;
                }
                $line->update([
                    'quantity' => $qty,
                    'remaining_qty' => round((float) $line->remaining_qty + $change, 3),
                    'unit_cost' => $item['unit_cost'],
                    'expiry_date' => $item['expiry_date'] ?? null,
                ]);

                if (isset($item['selling_price']) && $item['selling_price'] !== '') {
                    $product->selling_price = $item['selling_price'];
                }
                if ($change != 0) {
                    $inventory->move($product, $change, 'delivery', $reference, $userId);
                } else {
                    $product->save();
                }
            }

            // The product cost follows its latest delivery. An older delivery being fixed leaves the cost alone.
            foreach ($products as $productId => $costBefore) {
                $latest = $this->latestLine($productId);
                $cost = $latest && ($latest->delivery_id === $delivery->id || $wasLatest[$productId]) ? (float) $latest->unit_cost : $costBefore;
                Product::whereKey($productId)->update(['cost_price' => $cost]);
            }

            $total = $delivery->items()->get()->sum(fn ($line) => (float) $line->quantity * (float) $line->unit_cost);
            $delivery->update(['total_cost' => round($total, 2)]);
        });

        session()->flash('success', 'Delivery updated. Stock follows the changes.');

        return response()->json(['id' => $delivery->id, 'url' => route('deliveries.show', $delivery)]);
    }

    /** The product's line in its most recent delivery, by date received. */
    private function latestLine(int $productId): ?DeliveryItem
    {
        return DeliveryItem::join('deliveries', 'deliveries.id', '=', 'delivery_items.delivery_id')
            ->where('delivery_items.product_id', $productId)
            ->orderByDesc('deliveries.received_at')->orderByDesc('delivery_items.id')
            ->first(['delivery_items.delivery_id', 'delivery_items.unit_cost']);
    }

    /** Expiry dates can be filled in or corrected after saving. Stock and costs don't change. */
    public function updateExpiry(Request $request, Delivery $delivery)
    {
        $data = $request->validate([
            'expiry' => 'required|array',
            'expiry.*' => 'nullable|date',
        ], [], ['expiry.*' => 'expiry date']);

        $changed = 0;
        foreach ($delivery->items as $item) {
            if (array_key_exists($item->id, $data['expiry'])) {
                $item->expiry_date = $data['expiry'][$item->id];
                if ($item->isDirty('expiry_date')) {
                    $item->save();
                    $changed++;
                }
            }
        }

        return back()->with('success', $changed ? "Saved {$changed} expiry date".($changed === 1 ? '' : 's').'.' : 'No dates changed.');
    }

    /** Boxes in one line can expire on different dates: moves some pieces still on the shelf to a line of their own. */
    public function splitItem(Request $request, Delivery $delivery, DeliveryItem $item, Inventory $inventory)
    {
        abort_unless($item->delivery_id === $delivery->id, 404);

        $data = $request->validate([
            'quantity' => 'required|numeric|gt:0',
            'expiry_date' => 'required|date',
        ], [], ['quantity' => 'quantity to move', 'expiry_date' => 'expiry date']);

        DB::transaction(function () use ($data, $delivery, $item, $inventory) {
            $line = DeliveryItem::with('product.unit')->lockForUpdate()->findOrFail($item->id);
            $qty = round((float) $data['quantity'], 3);
            $inventory->assertQuantity($line->product, $qty);

            if ($qty > (float) $line->remaining_qty) {
                throw ValidationException::withMessages(['quantity' => 'Only '.qty($line->remaining_qty)." {$line->product->unit->abbreviation} of {$line->product->name} are still on the shelf."]);
            }
            if ($qty >= (float) $line->quantity) {
                throw ValidationException::withMessages(['quantity' => 'That is the whole line, so just change its date.']);
            }

            $line->update([
                'quantity' => round((float) $line->quantity - $qty, 3),
                'remaining_qty' => round((float) $line->remaining_qty - $qty, 3),
            ]);
            $delivery->items()->create([
                'product_id' => $line->product_id,
                'quantity' => $qty,
                'remaining_qty' => $qty,
                'unit_cost' => $line->unit_cost,
                'expiry_date' => $data['expiry_date'],
            ]);
        });

        return back()->with('success', 'Moved '.qty($data['quantity'])." {$item->product->unit->abbreviation} of {$item->product->name} to its own expiry date.");
    }
}
