<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** What a supplier's receipt calls a product, such as "NSCF 3N1 ORIG" billed per CS of 240 pieces. */
class ReceiptName extends Model
{
    protected $fillable = ['supplier_id', 'name', 'unit', 'product_id', 'pieces'];

    protected $casts = ['pieces' => 'decimal:3'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    /** Spacing and capitals differ from photo to photo, so names are compared without them. */
    public static function key(?string $text, int $length = 190): string
    {
        return Str::limit(Str::lower(Str::squish((string) $text)), $length, '');
    }

    /** Remembers the lines of a saved delivery that came from a photo. The newest answer wins. */
    public static function learn(?int $supplierId, array $items): void
    {
        foreach ($items as $item) {
            $name = static::key($item['receipt']['name'] ?? '');
            if ($name === '') {
                continue;
            }
            static::updateOrCreate(
                ['supplier_id' => $supplierId, 'name' => $name, 'unit' => static::key($item['receipt']['unit'] ?? '', 30)],
                ['product_id' => $item['product_id'], 'pieces' => $item['receipt']['pieces'] ?? null],
            );
        }
    }
}
