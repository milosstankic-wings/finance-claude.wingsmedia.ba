<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scenarios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->string('code', 20); // conservative, expected, optimistic
            $table->string('name', 80);
            $table->json('assumptions')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
            $table->unique(['organization_id', 'code']);
        });

        // Svaki plan ima izvor, iznos, očekivani datum izvršenja, dospijeće, status, odgovornu osobu i scenarij (codex 4.3).
        Schema::create('plan_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->foreignId('scenario_id')->nullable()->constrained()->comment('null = važi u svim scenarijima');
            $table->string('kind', 30); // receivable, payable, payroll, tax, import_vat, customs, transport, loan_principal, loan_interest, rent, marketing, refund, investment, owner, subscription, other
            $table->string('source_type', 120)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->foreignId('partner_id')->nullable()->constrained();
            $table->foreignId('bank_account_id')->nullable()->constrained();
            $table->string('title');
            $table->decimal('amount', 18, 4)->comment('pozitivno priliv, negativno odliv');
            $table->string('currency', 3);
            $table->date('due_on')->nullable();
            $table->date('expected_on');
            $table->string('certainty', 20)->default('expected'); // realized, confirmed, expected, estimated
            $table->string('status', 20)->default('planned'); // planned, overdue, realized, cancelled
            $table->foreignId('owner_user_id')->nullable()->constrained('users');
            $table->foreignId('realized_transaction_id')->nullable()->constrained('transactions');
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['organization_id', 'expected_on', 'status']);
            $table->index(['source_type', 'source_id']);
        });

        Schema::create('forecast_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->foreignId('scenario_id')->constrained();
            $table->date('as_of');
            $table->unsignedSmallInteger('horizon_days');
            $table->json('daily')->comment('projekcija po danu i računu');
            $table->json('summary')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'scenario_id', 'as_of']);
        });

        Schema::create('forecast_errors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('forecast_snapshot_id')->constrained();
            $table->date('week_start');
            $table->decimal('forecast_inflow', 18, 4)->nullable();
            $table->decimal('actual_inflow', 18, 4)->nullable();
            $table->decimal('forecast_outflow', 18, 4)->nullable();
            $table->decimal('actual_outflow', 18, 4)->nullable();
            $table->timestamps();
        });

        // „Danas za odluku“: ručna odluka samo mijenja plan, ne izvršava nalog.
        Schema::create('payment_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->foreignId('invoice_id')->nullable()->constrained();
            $table->foreignId('plan_event_id')->nullable()->constrained();
            $table->date('decision_date');
            $table->string('decision', 20); // pay, postpone, partial, hold
            $table->decimal('amount', 18, 4)->nullable();
            $table->date('new_expected_on')->nullable();
            $table->string('reason')->nullable();
            $table->foreignId('decided_by')->constrained('users');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_decisions');
        Schema::dropIfExists('forecast_errors');
        Schema::dropIfExists('forecast_snapshots');
        Schema::dropIfExists('plan_events');
        Schema::dropIfExists('scenarios');
    }
};
