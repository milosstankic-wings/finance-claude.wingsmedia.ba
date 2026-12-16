<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `version` je verzija dokumenta (dio jedinstvenog ključa, korekcija = novi red s version+1).
     * `lock_version` je optimistički lock protiv istovremene potvrde dvije osobe (codex test 7).
     * `corrects_invoice_id` povezuje korekciju s originalom koji ostaje (storno, ne brisanje).
     */
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedInteger('lock_version')->default(1)->after('version');
            $table->foreignId('corrects_invoice_id')->nullable()->after('related_invoice_id')->constrained('invoices');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('corrects_invoice_id');
            $table->dropColumn('lock_version');
        });
    }
};
