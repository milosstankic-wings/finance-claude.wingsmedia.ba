<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->foreignId('partner_id')->constrained();
            $table->foreignId('document_id')->nullable()->constrained();
            $table->string('direction', 10); // payable (ulazna), receivable (izlazna)
            $table->string('type', 20); // invoice, proforma, advance, final, credit_note
            $table->string('number', 80);
            $table->string('normalized_number', 80);
            $table->unsignedSmallInteger('fiscal_year');
            $table->date('issue_date')->nullable();
            $table->date('delivery_date')->nullable();
            $table->date('due_date')->nullable();
            $table->string('currency', 3);
            $table->decimal('fx_rate', 18, 8)->nullable()->comment('kurs prema BAM na dan dokumenta');
            $table->decimal('net_amount', 18, 4)->nullable();
            $table->decimal('tax_amount', 18, 4)->nullable();
            $table->decimal('discount_amount', 18, 4)->nullable();
            $table->decimal('shipping_amount', 18, 4)->nullable();
            $table->decimal('gross_amount', 18, 4);
            $table->string('status', 30)->default('received'); // received, recognized, verified, awaiting_approval, approved, payment_planned, partially_paid, paid, reconciled, rejected, duplicate, cancelled
            $table->foreignId('related_invoice_id')->nullable()->constrained('invoices')->comment('predračun ili avansna faktura na koju se konačna odnosi');
            $table->string('order_reference', 80)->nullable();
            $table->string('project', 80)->nullable();
            $table->string('brand', 80)->nullable();
            $table->string('payment_reference', 80)->nullable();
            $table->foreignId('partner_bank_account_id')->nullable()->constrained();
            $table->boolean('lines_complete')->default(false)->comment('nepotpune stavke se ne koriste za profitabilnost');
            $table->boolean('is_probable')->default(false)->comment('neodobrena vjerovatna obaveza: rizik u konzervativnom planu');
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('entered_by')->nullable()->constrained('users');
            $table->foreignId('verified_by')->nullable()->constrained('users');
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users');
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->string('erp_source_id', 80)->nullable()->index();
            $table->timestamp('erp_reconciled_at')->nullable();
            $table->string('sum_mismatch_note')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'partner_id', 'normalized_number', 'fiscal_year', 'type', 'version'], 'invoices_dedupe_key');
            $table->index(['organization_id', 'status', 'due_date']);
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained();
            $table->unsignedSmallInteger('line_no');
            $table->string('supplier_code', 80)->nullable();
            $table->string('ean', 20)->nullable();
            $table->string('sku', 80)->nullable();
            $table->string('name');
            $table->string('unit', 20)->nullable();
            $table->decimal('quantity', 18, 4)->nullable();
            $table->decimal('unit_price', 18, 6)->nullable();
            $table->decimal('discount_pct', 7, 4)->nullable();
            $table->decimal('tax_rate', 7, 4)->nullable();
            $table->decimal('amount', 18, 4)->nullable();
            $table->string('brand', 80)->nullable();
            $table->string('mapping_status', 20)->default('unmapped'); // unmapped, mapped, ignored
            $table->string('item_ref', 80)->nullable();
            $table->timestamps();
            $table->unique(['invoice_id', 'line_no']);
        });

        Schema::create('invoice_status_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained();
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->foreignId('user_id')->nullable()->constrained();
            $table->string('reason')->nullable();
            $table->timestamp('created_at');
        });

        // Veze više-prema-više: faktura ↔ transakcija / avans / knjižno odobrenje / kompenzacija.
        // Storno raspodjele je nova raspodjela sa reverses_allocation_id, originalna se ne briše.
        Schema::create('allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained();
            $table->string('type', 30); // payment, advance_applied, refund, credit_note, offset, cash
            $table->foreignId('transaction_id')->nullable();
            $table->foreignId('counter_invoice_id')->nullable()->constrained('invoices')->comment('avansna faktura čiji se iznos primjenjuje, ili knjižno odobrenje');
            $table->decimal('amount', 18, 4);
            $table->string('currency', 3);
            $table->decimal('fx_rate', 18, 8)->nullable();
            $table->foreignId('reverses_allocation_id')->nullable()->constrained('allocations');
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['transaction_id']);
        });

        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->foreignId('partner_id')->constrained();
            $table->string('number', 80);
            $table->date('ordered_on')->nullable();
            $table->date('expected_on')->nullable();
            $table->string('currency', 3);
            $table->decimal('total_amount', 18, 4)->nullable();
            $table->string('status', 20)->default('open'); // open, partially_received, received, cancelled
            $table->string('brand', 80)->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'partner_id', 'number']);
        });

        Schema::create('goods_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->foreignId('purchase_order_id')->nullable()->constrained();
            $table->foreignId('partner_id')->constrained();
            $table->string('number', 80)->nullable();
            $table->date('received_on');
            $table->string('currency', 3)->nullable();
            $table->decimal('total_amount', 18, 4)->nullable();
            $table->foreignId('document_id')->nullable()->constrained();
            $table->timestamps();
        });

        Schema::create('invoice_order_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained();
            $table->foreignId('purchase_order_id')->nullable()->constrained();
            $table->foreignId('goods_receipt_id')->nullable()->constrained();
            $table->decimal('amount', 18, 4)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_order_links');
        Schema::dropIfExists('goods_receipts');
        Schema::dropIfExists('purchase_orders');
        Schema::dropIfExists('allocations');
        Schema::dropIfExists('invoice_status_history');
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');
    }
};
