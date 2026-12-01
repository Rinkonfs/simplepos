<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'hide_in_shop')) {
                $table->boolean('hide_in_shop')->default(false)->after('is_active');
            }
        });

        Schema::table('orders', function (Blueprint $table) {
            if (!Schema::hasColumn('orders', 'delivery_option')) {
                $table->string('delivery_option', 100)->nullable()->after('delivery_type');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('delivery_option'));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('hide_in_shop'));
    }
};