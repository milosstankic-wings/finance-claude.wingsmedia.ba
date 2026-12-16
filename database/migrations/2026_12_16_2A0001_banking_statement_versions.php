<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Isti broj izvoda s drugačijim sadržajem mora se sačuvati za provjeru (codex 4.2), pa jedinstveni ključ
 * uključuje i hash sadržaja. Potpuni duplikat (isti hash) se i dalje ne upisuje.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('statements', function (Blueprint $table) {
            // Prvo novi indeksi, pa brisanje starog: MySQL ne dozvoljava brisanje jedinog indeksa koji nosi strani ključ bank_account_id.
            $table->unique(['bank_account_id', 'fiscal_year', 'statement_number', 'content_hash'], 'statements_number_content_unique');
            $table->index(['bank_account_id', 'fiscal_year', 'statement_number'], 'statements_number_index');
        });
        Schema::table('statements', function (Blueprint $table) {
            $table->dropUnique(['bank_account_id', 'fiscal_year', 'statement_number']);
        });
    }

    public function down(): void
    {
        Schema::table('statements', function (Blueprint $table) {
            $table->dropUnique('statements_number_content_unique');
            $table->dropIndex('statements_number_index');
            $table->unique(['bank_account_id', 'fiscal_year', 'statement_number']);
        });
    }
};
