<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kuriri (codex 5, X Express): pošiljka, naplaćeni otkup, dostava, povrat, provizija, obračun i bankovna uplata su jedan lanac,
 * ne četiri priliva. Obračun kurira postaje potraživanje od kurira (neto); otkup zatvara fakturu kupca kao dokumentovanu gotovinu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('courier_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->foreignId('file_id')->constrained('files');
            $table->string('courier', 30);
            $table->string('profile', 20); // shipments, settlement
            $table->unsignedInteger('row_count')->default(0);
            $table->unsignedInteger('imported')->default(0);
            $table->unsignedInteger('updated')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->unsignedInteger('unmatched')->default(0);
            $table->string('status', 20)->default('done'); // done, duplicate, failed
            $table->text('error')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
        });

        Schema::create('courier_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->string('courier', 30);
            $table->string('number', 80);
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->date('settled_on');
            $table->string('currency', 3)->default('BAM');
            $table->decimal('collected_amount', 18, 4)->default(0);  // zbir naplaćenih otkupa po obračunu
            $table->decimal('commission_amount', 18, 4)->default(0); // zbir provizija po obračunu
            $table->decimal('net_amount', 18, 4);                   // za isplatu
            $table->decimal('declared_net_amount', 18, 4)->nullable(); // neto iz dokumenta kurira kad je unesen; razlika = neslaganje
            $table->unsignedInteger('shipment_count')->default(0);
            $table->foreignId('invoice_id')->nullable()->constrained('invoices'); // potraživanje od kurira (neto)
            $table->foreignId('transaction_id')->nullable()->constrained('transactions');
            $table->string('status', 20)->default('open'); // open, paid, discrepancy
            $table->text('note')->nullable();
            $table->foreignId('file_id')->nullable()->constrained('files');
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->unique(['organization_id', 'courier', 'number']);
        });

        Schema::create('courier_shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->string('courier', 30);
            $table->string('shipment_number', 80);
            $table->string('reference', 120)->nullable();     // broj narudžbe ili fakture iz izvoza
            $table->string('recipient_name')->nullable();
            $table->foreignId('partner_id')->nullable()->constrained();
            $table->foreignId('invoice_id')->nullable()->constrained('invoices');
            $table->decimal('cod_amount', 18, 4)->nullable(); // otkup po izvozu pošiljki; null = nepoznato
            $table->string('currency', 3)->default('BAM');
            $table->date('shipped_on')->nullable();
            $table->date('delivered_on')->nullable();
            $table->date('returned_on')->nullable();
            $table->string('status', 20)->default('unknown'); // shipped, delivered, returned, lost, unknown
            $table->foreignId('settlement_id')->nullable()->constrained('courier_settlements');
            $table->decimal('settled_amount', 18, 4)->nullable();    // naplaćeno po obračunu
            $table->decimal('commission_amount', 18, 4)->nullable(); // provizija po obračunu
            $table->string('match_status', 20)->default('unmatched'); // unmatched, matched, ignored
            $table->string('match_note')->nullable();
            $table->string('discrepancy')->nullable(); // razlika otkup/obračun, provizija iznad očekivane
            $table->boolean('cod_allocated')->default(false); // otkup proknjižen na fakturu kupca
            $table->string('source', 30)->default('shipments'); // shipments, settlement
            $table->foreignId('courier_import_id')->nullable()->constrained('courier_imports');
            $table->timestamps();
            $table->unique(['organization_id', 'courier', 'shipment_number']);
            $table->index(['organization_id', 'status', 'settlement_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('courier_shipments');
        Schema::dropIfExists('courier_settlements');
        Schema::dropIfExists('courier_imports');
    }
};
