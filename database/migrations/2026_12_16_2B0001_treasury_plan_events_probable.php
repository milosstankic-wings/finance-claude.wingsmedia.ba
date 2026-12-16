<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_events', function (Blueprint $table) {
            // Neodobrena vjerovatna obaveza: rizik u konzervativnom planu, ne u optimističnom (codex 4.1.7, 4.3).
            $table->boolean('is_probable')->default(false)->after('certainty');
            // Dospjelo neplaćeno se prenosi u prvi dan; ovdje ostaje koliko dana kasni.
            $table->unsignedSmallInteger('days_overdue')->default(0)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('plan_events', function (Blueprint $table) {
            $table->dropColumn(['is_probable', 'days_overdue']);
        });
    }
};
