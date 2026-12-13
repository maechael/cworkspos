<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Who may use "Set all stock" on the Stock count page. The owner turns it on or off per account on User accounts. */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('can_set_all_stock')->default(false)->after('role');
        });

        // Owners start with it; Cashier + Inventory staff only when the owner gives it
        DB::table('users')->where('role', 'admin')->update(['can_set_all_stock' => true]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('can_set_all_stock');
        });
    }
};
