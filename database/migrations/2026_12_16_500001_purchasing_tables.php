<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Nabavka (codex 5): sačuvane simulacije proforme; narudžba nosi raspored novca da uđe u plan dok nije fakturisana. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_simulations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->foreignId('partner_id')->nullable()->constrained();
            $table->string('name');
            $table->json('inputs');
            $table->json('results');
            $table->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders');
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
        });
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->json('cash_schedule')->nullable()->after('total_amount'); // [{date, amount (negativno = odliv), currency, label}]
            $table->string('note')->nullable()->after('brand');
            $table->foreignId('created_by')->nullable()->after('note')->constrained('users');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['cash_schedule', 'note']);
        });
        Schema::dropIfExists('purchase_simulations');
    }
};
