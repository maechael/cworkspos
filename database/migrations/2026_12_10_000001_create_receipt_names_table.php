<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a supplier's receipt calls each product, and how many pieces are in the unit it bills by.
     * Saved with each delivery read from a photo, so the next receipt from that supplier fills in by itself.
     */
    public function up(): void
    {
        Schema::create('receipt_names', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name', 190)->index();
            $table->string('unit', 30)->default('');
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->decimal('pieces', 12, 3)->nullable();
            $table->timestamps();
            $table->unique(['supplier_id', 'name', 'unit']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receipt_names');
    }
};
