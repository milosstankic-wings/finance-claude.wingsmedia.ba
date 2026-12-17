<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recurring_suggestion_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->string('suggestion_key', 64)->comment('otisak druge strane; broj računa se ne čuva');
            $table->string('decision', 20); // accepted, dismissed
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->unique(['organization_id', 'suggestion_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recurring_suggestion_decisions');
    }
};
