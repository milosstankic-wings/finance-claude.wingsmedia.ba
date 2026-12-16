<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Naplata (codex 4.4): limit kupca, vrsta kupca, odgovorna osoba već postoji (owner_user_id); obećana uplata po fakturi. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partners', function (Blueprint $table) {
            $table->decimal('credit_limit', 18, 4)->nullable()->after('default_currency'); // null = nema limita (nije nula)
            $table->string('customer_kind', 20)->nullable()->after('credit_limit'); // regular, tender, public, guarantee
        });
        Schema::table('invoices', function (Blueprint $table) {
            $table->date('promised_on')->nullable()->after('payment_reference');
            $table->string('promise_note')->nullable()->after('promised_on');
            $table->foreignId('promised_by')->nullable()->after('promise_note')->constrained('users');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('promised_by');
            $table->dropColumn(['promised_on', 'promise_note']);
        });
        Schema::table('partners', function (Blueprint $table) {
            $table->dropColumn(['credit_limit', 'customer_kind']);
        });
    }
};
