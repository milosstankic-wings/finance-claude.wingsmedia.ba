<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Broj izvoda iz CSV izvoza je „CSV-<od>_<do>“ (25 znakova); MySQL odbija duže od 20, SQLite je to prećutao. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('statements', function (Blueprint $table) {
            $table->string('statement_number', 60)->change();
        });
    }

    public function down(): void
    {
        Schema::table('statements', function (Blueprint $table) {
            $table->string('statement_number', 20)->change();
        });
    }
};
