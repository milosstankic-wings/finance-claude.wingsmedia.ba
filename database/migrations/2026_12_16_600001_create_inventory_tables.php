<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zalihe (codex 5): artikli s vlastitim identitetom, mapiranje spoljnih šifri uz potvrdu, kretanja po lokaciji,
 * serije (lotovi) za starost po prijemu i preostaloj količini (FIFO procjena kad izvor nema serije).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->string('sku', 80);
            $table->string('ean', 40)->nullable();
            $table->string('name');
            $table->string('brand', 80)->nullable();
            $table->string('variant', 120)->nullable(); // boja/veličina u jednom polju kad izvor ne razdvaja
            $table->string('color', 60)->nullable();
            $table->string('size', 40)->nullable();
            $table->string('collection', 80)->nullable();
            $table->string('season', 40)->nullable();
            $table->string('category', 80)->nullable();
            $table->string('unit', 10)->default('kom');
            $table->decimal('last_cost', 18, 4)->nullable(); // posljednja poznata nabavna cijena; null = nepoznato
            $table->string('cost_currency', 3)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->unique(['organization_id', 'sku']);
            $table->index(['organization_id', 'ean']);
            $table->index(['organization_id', 'brand']);
        });

        Schema::create('item_aliases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->string('source', 60);          // komoran, sync, webshop:<ime>, supplier:<id>
            $table->string('external_code', 120);  // šifra u izvoru
            $table->string('external_name')->nullable();
            $table->json('raw')->nullable();       // prvi red iz kojeg je nastao (bez cijena nabavke u logu)
            $table->foreignId('item_id')->nullable()->constrained('items');
            $table->foreignId('suggested_item_id')->nullable()->constrained('items');
            $table->string('status', 20)->default('pending'); // pending, suggested, mapped, ignored
            $table->foreignId('confirmed_by')->nullable()->constrained('users');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'source', 'external_code']);
        });

        Schema::create('stock_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->string('code', 40);
            $table->string('name');
            $table->string('kind', 20)->default('warehouse'); // warehouse, shop, transit, consignment
            $table->timestamps();
            $table->unique(['organization_id', 'code']);
        });

        Schema::create('stock_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->foreignId('file_id')->constrained('files');
            $table->string('source', 60);
            $table->string('profile', 20); // movements, snapshot
            $table->unsignedInteger('row_count')->default(0);
            $table->unsignedInteger('imported')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->unsignedInteger('unmapped')->default(0);
            $table->string('status', 20)->default('done'); // done, duplicate, failed
            $table->text('error')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->foreignId('item_alias_id')->nullable()->constrained('item_aliases');
            $table->foreignId('item_id')->nullable()->constrained('items'); // null dok mapiranje čeka potvrdu
            $table->foreignId('location_id')->constrained('stock_locations');
            $table->string('kind', 20); // opening, receipt, sale, return, transfer_in, transfer_out, adjustment
            $table->decimal('quantity', 18, 3);   // s predznakom: ulaz +, izlaz −
            $table->decimal('unit_cost', 18, 4)->nullable(); // nabavna po jedinici (ulazi); null = nepoznato
            $table->string('currency', 3)->nullable();
            $table->date('moved_on');
            $table->string('reference', 120)->nullable();
            $table->string('channel', 60)->nullable();   // webshop, maloprodaja, veleprodaja
            $table->foreignId('partner_id')->nullable()->constrained();
            $table->string('source', 60);
            $table->string('source_ref', 120);           // jedinstveno po izvoru: hash reda ili ID
            $table->foreignId('stock_import_id')->nullable()->constrained('stock_imports');
            $table->boolean('applied')->default(false);  // da li je ušlo u serije (lotove)
            $table->timestamps();
            $table->unique(['organization_id', 'source', 'source_ref']);
            $table->index(['organization_id', 'item_id', 'location_id']);
        });

        Schema::create('stock_lots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->foreignId('item_id')->constrained('items');
            $table->foreignId('location_id')->constrained('stock_locations');
            $table->date('received_on');                 // datum prvog prijema; interni transfer ga ne mijenja
            $table->decimal('quantity_in', 18, 3);
            $table->decimal('quantity_left', 18, 3);
            $table->decimal('unit_cost', 18, 4)->nullable();
            $table->string('currency', 3)->nullable();
            $table->boolean('estimated')->default(false); // FIFO procjena (izvor nema serije) ili usklađenje bez prijema
            $table->foreignId('origin_lot_id')->nullable()->constrained('stock_lots');
            $table->foreignId('movement_id')->nullable()->constrained('stock_movements');
            $table->timestamps();
            $table->index(['organization_id', 'item_id', 'location_id', 'received_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_lots');
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('stock_imports');
        Schema::dropIfExists('stock_locations');
        Schema::dropIfExists('item_aliases');
        Schema::dropIfExists('items');
    }
};
