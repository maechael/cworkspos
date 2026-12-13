@extends('layouts.app', ['title' => 'Stock counts'])

@section('actions')
    <a href="{{ route('stock-counts.create') }}" class="btn btn-primary">Start a count</a>
@endsection

@section('content')
    @if (auth()->user()->canSetAllStock())
        {{-- Opens to a small form; saved as a stock count, so it can be looked back on like any count --}}
        <details class="card mb-4 p-4" @if ($errors->has('quantity') || old('quantity') !== null) open @endif>
            <summary class="cursor-pointer font-semibold">Set all stock to one number</summary>
            <form method="POST" action="{{ route('stock-counts.set-all') }}" class="mt-3 grid gap-3 sm:grid-cols-[10rem_14rem_1fr_auto] sm:items-end"
                  onsubmit="return confirm('Change the stock of ' + (this.category_id.selectedIndex ? 'every product in ' + this.category_id.options[this.category_id.selectedIndex].text : 'EVERY active product') + ' to ' + this.quantity.value + '? This is saved as a stock count.')">
                @csrf
                <div>
                    <label class="label" for="set-all-qty">New stock</label>
                    <input id="set-all-qty" type="number" name="quantity" min="0" step="any" value="{{ old('quantity') }}" class="input" required placeholder="e.g. 100">
                    @error('quantity')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label class="label" for="set-all-category">Products</label>
                    <select id="set-all-category" name="category_id" class="input">
                        <option value="">All active products</option>
                        @foreach ($categories as $cat)
                            <option value="{{ $cat->id }}" @selected(old('category_id') == $cat->id)>Only {{ $cat->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="label" for="set-all-notes">Notes</label>
                    <input id="set-all-notes" name="notes" value="{{ old('notes') }}" maxlength="500" class="input" placeholder="e.g. Opening stock">
                </div>
                <button class="btn btn-primary">Set stock</button>
            </form>
            <p class="mt-2 text-xs text-slate-500">Inactive products are left alone. Every change shows in Stock movements as part of this count.</p>
        </details>
    @endif

    <div class="card overflow-x-auto">
        <table class="table">
            <thead><tr><th>Ref</th><th>Date</th><th>Counted by</th><th>Notes</th><th class="text-right">Items</th><th class="text-right">Net difference</th><th></th></tr></thead>
            <tbody>
            @forelse ($counts as $c)
                <tr>
                    <td class="font-mono text-sm">SC-{{ str_pad($c->id, 5, '0', STR_PAD_LEFT) }}</td>
                    <td>{{ $c->created_at->format('M j, Y g:i A') }}</td>
                    <td>{{ $c->user->name }}</td>
                    <td class="text-slate-500">{{ $c->notes }}</td>
                    <td class="text-right">{{ $c->items_count }}</td>
                    <td class="text-right font-semibold {{ $c->net_variance < 0 ? 'text-red-600' : '' }}">{{ $c->net_variance > 0 ? '+' : '' }}{{ qty($c->net_variance) }}</td>
                    <td class="text-right"><a href="{{ route('stock-counts.show', $c) }}" class="text-sm text-brand-700 hover:underline">View</a></td>
                </tr>
            @empty
                <tr><td colspan="7" class="py-8 text-center text-slate-400">No counts yet. Start one and scan the shelves.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-3">{{ $counts->links() }}</div>
@endsection
