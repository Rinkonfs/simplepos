<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('tax_amount', 12, 2)->default(0)->after('adjustment_amount');
            $table->decimal('shipping_fee', 12, 2)->default(0)->after('tax_amount');
            $table->decimal('fulfillment_cost', 12, 2)->default(0)->after('shipping_fee');
            $table->decimal('gateway_fee', 12, 2)->default(0)->after('fulfillment_cost');
            $table->decimal('refund_amount', 12, 2)->default(0)->after('gateway_fee');
            $table->enum('payout_status', ['pending', 'settled'])->default('settled')->after('payment_status');
        });

        Schema::create('accounting_entries', function (Blueprint $table) {
            $table->id();
            $table->date('entry_date');
            $table->enum('category', ['expense', 'asset', 'liability', 'equity']);
            $table->string('account_name'); // e.g. Rent, Salary, Utilities, Cash Capital, Bank Loan
            $table->decimal('amount', 12, 2);
            $table->string('payment_method')->default('cash');
            $table->string('description')->nullable();
            $table->foreignId('user_id')->constrained();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_entries');
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['tax_amount', 'shipping_fee', 'fulfillment_cost', 'gateway_fee', 'refund_amount', 'payout_status']);
        });
    }
};