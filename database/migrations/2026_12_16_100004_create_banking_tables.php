<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banks', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique(); // nlb, asa, atos
            $table->string('name');
            $table->string('bic', 11)->nullable();
            $table->json('statement_sender_addresses')->nullable();
            $table->timestamps();
        });

        Schema::create('bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->foreignId('bank_id')->constrained();
            $table->string('name', 80);
            $table->string('account_number', 40);
            $table->string('iban', 40)->nullable();
            $table->string('currency', 3);
            $table->string('type', 20)->default('current'); // current, fx, loan, revolving
            $table->decimal('overdraft_limit', 18, 4)->default(0);
            $table->decimal('opening_balance', 18, 4)->nullable();
            $table->date('opening_balance_date')->nullable();
            $table->unsignedSmallInteger('expected_statement_interval_days')->default(1);
            $table->string('booking_order', 20)->default('credits_first')->comment('redoslijed knjiženja: prilivi pa odlivi ili obrnuto');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['bank_id', 'account_number', 'currency']);
        });

        // Kreditni limit nije novac (codex 4.2). Dug se računa jednom.
        Schema::create('credit_facilities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->foreignId('bank_id')->constrained();
            $table->foreignId('bank_account_id')->nullable()->constrained();
            $table->string('name');
            $table->string('type', 20); // overdraft, revolving, term_loan
            $table->string('currency', 3);
            $table->decimal('limit_amount', 18, 4);
            $table->decimal('drawn_amount', 18, 4)->default(0);
            $table->decimal('interest_rate_pct', 7, 4)->nullable();
            $table->date('maturity_date')->nullable();
            $table->date('as_of')->nullable();
            $table->string('purpose', 80)->nullable()->comment('npr. hala');
            $table->boolean('principal_interest_split_unknown')->default(false);
            $table->timestamps();
        });

        Schema::create('statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_account_id')->constrained();
            $table->foreignId('file_id')->nullable()->constrained();
            $table->string('statement_number', 20);
            $table->unsignedSmallInteger('fiscal_year');
            $table->date('statement_date');
            $table->decimal('opening_balance', 18, 4)->nullable();
            $table->decimal('closing_balance', 18, 4)->nullable();
            $table->decimal('total_debit', 18, 4)->nullable();
            $table->decimal('total_credit', 18, 4)->nullable();
            $table->string('parser', 40)->nullable();
            $table->string('source', 20)->default('upload'); // upload, mail
            $table->string('status', 20)->default('staged'); // staged, accepted, needs_review, duplicate, rejected
            $table->json('control_results')->nullable();
            $table->string('content_hash', 64)->nullable()->comment('hash normalizovanog sadržaja: isti broj s drugim sadržajem traži provjeru');
            $table->foreignId('imported_by')->nullable()->constrained('users');
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('accepted_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->unique(['bank_account_id', 'fiscal_year', 'statement_number']);
        });

        Schema::create('statement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('statement_id')->constrained();
            $table->unsignedSmallInteger('line_no');
            $table->date('booking_date')->nullable();
            $table->date('value_date')->nullable();
            $table->string('bank_reference', 80)->nullable();
            $table->string('counterparty_name')->nullable();
            $table->string('counterparty_account', 40)->nullable();
            $table->string('counterparty_bank')->nullable();
            $table->string('description', 500)->nullable();
            $table->string('payment_reference', 120)->nullable();
            $table->decimal('debit', 18, 4)->default(0);
            $table->decimal('credit', 18, 4)->default(0);
            $table->decimal('running_balance', 18, 4)->nullable();
            $table->json('raw')->nullable();
            $table->timestamps();
            $table->unique(['statement_id', 'line_no']);
        });

        // Transakcija nastaje tek kad je izvod prihvaćen. amount < 0 je odliv.
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->foreignId('bank_account_id')->constrained();
            $table->foreignId('statement_id')->nullable()->constrained();
            $table->foreignId('statement_line_id')->nullable()->constrained();
            $table->date('booked_on');
            $table->date('value_date')->nullable();
            $table->decimal('amount', 18, 4);
            $table->string('currency', 3);
            $table->decimal('amount_bam', 18, 4)->nullable()->comment('protivvrijednost po kursu na dan, nikad današnji kurs');
            $table->decimal('fx_rate', 18, 8)->nullable();
            $table->string('counterparty_name')->nullable();
            $table->string('counterparty_account', 40)->nullable();
            $table->string('reference', 120)->nullable();
            $table->string('description', 500)->nullable();
            $table->string('kind', 30)->default('unclassified'); // external, internal_transfer, fx_conversion, fee, interest, loan_drawdown, loan_principal, card_reservation, cash, unclassified
            $table->string('flow_class', 20)->default('unclassified'); // operating, investing, financing, owner, internal, unclassified
            $table->foreignId('transfer_link_id')->nullable();
            $table->string('match_status', 20)->default('unmatched'); // unmatched, suggested, matched, partially_matched, ignored
            $table->string('classified_by', 20)->nullable(); // rule, user, erp
            $table->string('source_type', 20)->default('statement'); // statement, cash
            $table->timestamps();
            $table->unique(['statement_line_id']);
            $table->index(['bank_account_id', 'booked_on']);
            $table->index(['organization_id', 'match_status']);
        });

        Schema::create('transfer_links', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20); // internal_transfer, fx_conversion
            $table->foreignId('out_transaction_id')->constrained('transactions');
            $table->foreignId('in_transaction_id')->constrained('transactions');
            $table->foreignId('fee_transaction_id')->nullable()->constrained('transactions');
            $table->decimal('fx_rate', 18, 8)->nullable();
            $table->decimal('conversion_cost_bam', 18, 4)->nullable();
            $table->string('linked_by', 20)->default('rule');
            $table->timestamps();
            $table->unique(['out_transaction_id', 'in_transaction_id']);
        });

        Schema::create('fx_rates', function (Blueprint $table) {
            $table->id();
            $table->date('rate_date');
            $table->string('currency', 3);
            $table->decimal('rate_to_bam', 18, 8);
            $table->string('source', 40); // cbbh, bank_statement, manual
            $table->timestamps();
            $table->unique(['rate_date', 'currency', 'source']);
        });

        Schema::create('card_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_account_id')->constrained();
            $table->date('reserved_on');
            $table->decimal('amount', 18, 4);
            $table->string('currency', 3);
            $table->string('description')->nullable();
            $table->foreignId('settled_transaction_id')->nullable()->constrained('transactions');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('card_reservations');
        Schema::dropIfExists('fx_rates');
        Schema::dropIfExists('transfer_links');
        Schema::dropIfExists('transactions');
        Schema::dropIfExists('statement_lines');
        Schema::dropIfExists('statements');
        Schema::dropIfExists('credit_facilities');
        Schema::dropIfExists('bank_accounts');
        Schema::dropIfExists('banks');
    }
};
