<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ReceiptName;
use App\Models\Supplier;
use Illuminate\Support\Str;

/**
 * Finds which product each receipt line is. In order: what an earlier delivery taught it, a printed barcode,
 * then the closest name. A match by name is only a guess, so the screen asks for a yes.
 */
class ReceiptMatcher
{
    private const GUESS = 0.72; // at least this close to fill the product in

    private const LEAD = 0.08; // and this much closer than the next one

    private const SUGGEST = 0.3; // close enough to offer

    private const SINGLE_UNITS = ['pc', 'pcs', 'pce', 'pces', 'piece', 'pieces', 'ea', 'each', 'kg', 'kgs', 'kilo', 'kilos'];

    private const COMPANY_WORDS = ['inc', 'corp', 'corporation', 'co', 'company', 'enterprises', 'enterprise', 'trading', 'store', 'supplier', 'distributor', 'distributors'];

    /** @var array<string, float> */
    private array $alike = [];

    public function match(array $receipt): array
    {
        $names = Product::where('is_active', true)->pluck('name', 'id')->map(fn ($name) => $this->tokens($name))->all();
        $weights = $this->weights($names);
        $supplierId = $this->supplier($receipt['supplier_name']);

        $found = array_map(fn ($line) => $this->find($line, $supplierId, $names, $weights), $receipt['lines']);

        $ids = collect($found)->flatMap(fn ($f) => [$f['id'], ...$f['suggestions']])->filter()->unique()->values();
        $scan = Product::with('unit', 'category')->findMany($ids)->mapWithKeys(fn ($p) => [$p->id => $p->toScanArray()]);

        return [
            ...$receipt,
            'supplier_id' => $supplierId,
            'lines' => array_map(function ($line, $f) use ($scan) {
                $unit = ReceiptName::key($line['unit']);
                $product = $f['id'] ? $scan->get($f['id']) : null;
                $single = $unit === '' || in_array(rtrim($unit, '.'), self::SINGLE_UNITS, true) || ($product && $unit === Str::lower((string) $product['unit']));

                return [
                    ...$line,
                    'product' => $product,
                    'guess' => $f['guess'],
                    'suggestions' => collect($f['suggestions'])->map(fn ($id) => $scan->get($id))->filter()->values()->all(),
                    // How many of the product one billed unit is. Null for a case or box whose count isn't known yet.
                    'pieces' => $f['pieces'] ?? ($single ? 1.0 : $line['pieces_per_unit']),
                    'bulk' => ! $single,
                ];
            }, $receipt['lines'], $found),
        ];
    }

    private function find(array $line, ?int $supplierId, array $names, array $weights): array
    {
        $none = ['id' => null, 'guess' => false, 'pieces' => null, 'suggestions' => []];

        if ($known = $this->remembered($line, $supplierId, $names)) {
            return ['id' => $known->product_id, 'pieces' => $known->pieces === null ? null : (float) $known->pieces] + $none;
        }

        if ($line['code'] !== null) {
            $variants = Product::barcodeVariants($line['code']);
            if ($id = Product::where('is_active', true)->whereIn('barcode', $variants)->value('id')) {
                return ['id' => $id] + $none;
            }
            $extra = ProductBarcode::whereIn('barcode', $variants)->whereHas('product', fn ($q) => $q->where('is_active', true))->first();
            if ($extra) {
                return ['id' => $extra->product_id, 'pieces' => $extra->pieces > 1 ? (float) $extra->pieces : null] + $none;
            }
        }

        $words = $this->tokens($line['name']);
        $scores = [];
        foreach ($names as $id => $name) {
            $score = $this->score($words, $name, $weights);
            if ($score >= self::SUGGEST) {
                $scores[$id] = $score;
            }
        }
        arsort($scores);
        $ids = array_slice(array_keys($scores), 0, 4);
        $best = array_values($scores);
        $close = $best && $best[0] >= self::GUESS && $best[0] - ($best[1] ?? 0) >= self::LEAD;

        return ['id' => $close ? $ids[0] : null, 'guess' => $close, 'suggestions' => $ids] + $none;
    }

    /** What earlier deliveries say this line is: this supplier's own first, and the same unit first. */
    private function remembered(array $line, ?int $supplierId, array $active): ?ReceiptName
    {
        $unit = ReceiptName::key($line['unit'], 30);
        // Until the receipt_names table is migrated, receipts still work, without the memory
        $rows = rescue(fn () => ReceiptName::where('name', ReceiptName::key($line['name']))->latest('updated_at')->get(), collect(), false)
            ->filter(fn ($row) => isset($active[$row->product_id]));
        $best = $rows->sortByDesc(fn ($row) => ($row->supplier_id === $supplierId ? 2 : 0) + ($row->unit === $unit ? 1 : 0))->first();
        if ($best && $best->unit !== $unit) {
            $best->pieces = null; // a case and a pack hold different counts
        }

        return $best;
    }

    private function supplier(?string $name): ?int
    {
        $plain = function (?string $text) {
            $words = $this->tokens((string) $text);

            return array_values(array_diff($words, self::COMPANY_WORDS)) ?: $words;
        };
        $words = $plain($name);
        $best = Supplier::get(['id', 'name'])
            ->map(fn ($s) => ['id' => $s->id, 'score' => $this->score($words, $plain($s->name))])
            ->sortByDesc('score')->first();

        return $best && $best['score'] >= 0.75 ? $best['id'] : null;
    }

    /** "Nescafé 3-in-1 Orig 28 g x 10's" gives nescafe, 3n1, orig, 28g */
    public function tokens(string $name): array
    {
        $text = Str::lower(Str::ascii($name));
        $text = preg_replace('/\b(\d)\s*-?\s*(?:in|n)\s*-?\s*(\d)\b/', '$1n$2', $text);
        $text = preg_replace_callback('/(\d+(?:\.\d+)?)\s*(kgs?|kilos?|grams?|gms?|g|ml|ltrs?|liters?|litres?|l)(?=x\d|\b)/', function ($m) {
            [$unit, $times] = match (true) {
                $m[2][0] === 'k' => ['g', 1000],
                $m[2][0] === 'g' => ['g', 1],
                $m[2] === 'ml' => ['ml', 1],
                default => ['ml', 1000],
            };

            return ' '.round((float) $m[1] * $times).$unit.' ';
        }, $text);
        $text = preg_replace("/\b\d+\s*'?s\b/", ' ', $text); // pack counts such as 10's
        $words = preg_split('/[^a-z0-9]+/', str_replace("'", '', $text), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_unique(array_diff($words, ['x', 'the', 'of', 'by', 'and', 'pc', 'pcs'])));
    }

    /** A word many products share, such as "noodles", says less than a rare one. */
    private function weights(array $names): array
    {
        $counts = array_count_values(array_merge([], ...array_values($names)));
        $total = count($names);

        return array_map(fn ($count) => log(1 + $total / $count), $counts);
    }

    /** How much two names share, 0 to 1. */
    public function score(array $a, array $b, array $weights = []): float
    {
        if (! $a || ! $b) {
            return 0;
        }
        $usual = $weights ? 0.6 * max($weights) : 1;
        $covered = function (array $from, array $in) use ($weights, $usual) {
            $sum = $all = 0;
            foreach ($from as $word) {
                $weight = $weights[$word] ?? $usual;
                $all += $weight;
                $sum += $weight * max(array_map(fn ($other) => $this->alike($word, $other), $in));
            }

            return $sum / $all;
        };
        $x = $covered($a, $b);
        if ($x == 0) {
            return 0;
        }
        $y = $covered($b, $a);
        $score = $x + $y > 0 ? 2 * $x * $y / ($x + $y) : 0;

        // The same item in another size is another product
        $sizes = fn ($words) => preg_grep('/^\d+(g|ml)$/', $words);
        if ($sizes($a) && $sizes($b) && ! array_intersect($sizes($a), $sizes($b))) {
            $score *= 0.6;
        }

        return $score;
    }

    /** Receipts shorten words: "choc" or "chclt" for chocolate. */
    private function alike(string|int $a, string|int $b): float
    {
        [$a, $b] = [(string) $a, (string) $b];
        if ($a === $b) {
            return 1;
        }
        if ($a[0] !== $b[0]) {
            return 0;
        }
        if (strlen($a) > strlen($b)) {
            [$a, $b] = [$b, $a];
        }

        return $this->alike["{$a} {$b}"] ??= match (true) {
            strlen($a) < 3, (bool) preg_match('/\d/', $a.$b) => 0.0,
            str_starts_with($b, $a) => 0.9,
            strlen($a) >= 5 && levenshtein($a, $b) <= 1 => 0.9,
            (bool) preg_match('/^'.implode('.*', str_split($a)).'/', $b) => 0.75,
            default => 0.0,
        };
    }
}
