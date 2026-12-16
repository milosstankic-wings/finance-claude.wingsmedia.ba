<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Poreski kalendar (codex 5): pravila se verzionišu po datumu važenja, obaveze po periodu
 * s procjenom aplikacije i potvrdom knjigovođe. Nepoznat iznos ostaje null, nikad nula.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->string('kind', 30); // vat, import_vat, profit_advance, profit_annual
            $table->date('valid_from');
            $table->decimal('rate', 8, 4)->nullable();           // stopa u %, npr. 17.0000 (PDV)
            $table->decimal('fixed_amount', 18, 4)->nullable();  // mjesečna akontacija (poreza na dobit) u KM; null = nepoznato
            $table->unsignedTinyInteger('due_day')->default(10); // dan u mjesecu dospijeća
            $table->unsignedTinyInteger('due_month_offset')->default(1); // koliko mjeseci nakon kraja perioda
            $table->string('period', 10)->default('month'); // month, year
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->unique(['organization_id', 'kind', 'valid_from']);
        });

        Schema::create('tax_obligations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->string('kind', 30);
            $table->date('period_start');
            $table->date('period_end');
            $table->date('due_on');
            $table->string('currency', 3)->default('BAM');
            $table->decimal('estimated_amount', 18, 4)->nullable(); // procjena aplikacije; negativno = očekivani povrat
            $table->json('basis')->nullable();                      // iz čega je procjena: izlazni PDV, ulazni PDV, broj faktura bez PDV polja
            $table->decimal('confirmed_amount', 18, 4)->nullable(); // potvrda knjigovođe (iz prijave)
            $table->foreignId('confirmed_by')->nullable()->constrained('users');
            $table->timestamp('confirmed_at')->nullable();
            $table->string('status', 20)->default('estimated'); // estimated, confirmed, paid, refund
            $table->foreignId('paid_transaction_id')->nullable()->constrained('transactions');
            $table->string('note')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'kind', 'period_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_obligations');
        Schema::dropIfExists('tax_rules');
    }
};
