<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Okvirni kredit kako ga iskazuje izvod: ASA svaki dan zatvara račun na 0,00, a dug vodi posebno. null = izvod ga ne navodi. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('statements', function (Blueprint $table) {
            $table->decimal('credit_limit', 18, 4)->nullable();
            $table->decimal('credit_drawn', 18, 4)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('statements', fn (Blueprint $table) => $table->dropColumn(['credit_limit', 'credit_drawn']));
    }
};
