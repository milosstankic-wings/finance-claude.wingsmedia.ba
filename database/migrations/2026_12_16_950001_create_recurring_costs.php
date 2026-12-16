<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recurring_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->string('kind', 30)->comment('vrsta plan događaja: payroll, rent, utilities...');
            $table->string('name', 120);
            $table->foreignId('partner_id')->nullable()->constrained();
            $table->string('currency', 3);
            $table->unsignedTinyInteger('interval_months')->default(1)->comment('1, 3, 6 ili 12');
            $table->date('first_due_on')->comment('dan u mjesecu se uzima iz ovog datuma');
            $table->date('ends_on')->nullable()->comment('posljednji dan do kog dospijeća nastaju');
            $table->boolean('is_estimate')->default(false);
            $table->boolean('arrives_as_invoice')->default(false)->comment('faktura partnera s dospijećem u istom mjesecu zamjenjuje planirani iznos');
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['organization_id', 'ends_on']);
        });

        // Promjena iznosa je nova verzija s datumom važenja; stari iznos ostaje.
        Schema::create('recurring_cost_amounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recurring_cost_id')->constrained()->cascadeOnDelete();
            $table->date('valid_from');
            $table->decimal('amount', 18, 4)->nullable()->comment('null = nepoznato, ne nula');
            $table->string('reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['recurring_cost_id', 'valid_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recurring_cost_amounts');
        Schema::dropIfExists('recurring_costs');
    }
};
