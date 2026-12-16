<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_attachments', function (Blueprint $table) {
            $table->text('error')->nullable()->after('status'); // razlog zašto prilog nije obrađen (bez sadržaja priloga)
        });
    }

    public function down(): void
    {
        Schema::table('mail_attachments', function (Blueprint $table) {
            $table->dropColumn('error');
        });
    }
};
