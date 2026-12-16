<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fizičko, rezervisano, raspoloživo, u dolasku i avansirano (codex 5): stavke narudžbi dobavljaču s prijemom po stavci
 * i narudžbe kupaca kao izvor rezervacija. Stavka se veže za artikal direktno (izbor korisnika) ili preko potvrđene šifre.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders');
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('item_id')->nullable()->constrained('items');
            $table->foreignId('item_alias_id')->nullable()->constrained('item_aliases'); // šifra dobavljača koja čeka ili ima potvrdu
            $table->string('code', 120)->nullable();
            $table->string('name');
            $table->decimal('quantity', 18, 3);
            $table->decimal('unit_price', 18, 4)->nullable(); // u valuti narudžbe; null = nepoznato
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->unique(['purchase_order_id', 'line_no']);
        });

        Schema::create('goods_receipt_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goods_receipt_id')->constrained('goods_receipts');
            $table->foreignId('purchase_order_line_id')->constrained('purchase_order_lines');
            $table->decimal('quantity', 18, 3);
            $table->timestamps();
        });

        Schema::create('sales_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->string('source', 60);
            $table->string('number', 120);
            $table->date('ordered_on')->nullable();
            $table->string('channel', 60)->nullable();
            $table->string('status', 20)->default('open'); // open, shipped, cancelled, unknown
            $table->string('source_status', 80)->nullable(); // status kako piše u fajlu
            $table->foreignId('stock_import_id')->nullable()->constrained('stock_imports');
            $table->timestamps();
            $table->unique(['organization_id', 'source', 'number']);
            $table->index(['organization_id', 'status']);
        });

        Schema::create('sales_order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_order_id')->constrained('sales_orders');
            $table->foreignId('item_alias_id')->constrained('item_aliases');
            $table->decimal('quantity', 18, 3);
            $table->decimal('shipped_quantity', 18, 3)->default(0);
            $table->timestamps();
            $table->unique(['sales_order_id', 'item_alias_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_order_lines');
        Schema::dropIfExists('sales_orders');
        Schema::dropIfExists('goods_receipt_lines');
        Schema::dropIfExists('purchase_order_lines');
    }
};
