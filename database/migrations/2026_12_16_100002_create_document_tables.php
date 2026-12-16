<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Neizmijenjen original pod nasumičnim ključem, SHA-256 i izvor (codex 4.1.1).
        Schema::create('files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->string('storage_key', 120)->unique();
            $table->string('original_name');
            $table->string('mime', 100);
            $table->string('detected_mime', 100)->nullable();
            $table->unsignedBigInteger('size');
            $table->string('sha256', 64);
            $table->unsignedSmallInteger('pages')->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('source', 20); // upload, mail, erp, worker
            $table->string('source_ref')->nullable()->comment('npr. Message-ID mejla');
            $table->string('quarantine_status', 20)->default('pending'); // pending, clean, rejected
            $table->string('quarantine_note')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->unique(['organization_id', 'sha256']);
        });

        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->foreignId('file_id')->constrained();
            $table->string('type', 30)->default('unknown'); // invoice, proforma, advance_invoice, final_invoice, credit_note, delivery_note, goods_receipt, customs, transport, contract, statement, other, unknown
            $table->string('direction', 10)->nullable(); // in, out
            $table->string('status', 30)->default('received'); // received, recognized, verified, awaiting_approval, approved, rejected, duplicate, split
            $table->foreignId('partner_id')->nullable()->constrained();
            $table->string('number', 80)->nullable();
            $table->date('document_date')->nullable();
            $table->date('due_date')->nullable();
            $table->string('currency', 3)->nullable();
            $table->decimal('total_amount', 18, 4)->nullable();
            $table->foreignId('possible_duplicate_of')->nullable()->constrained('documents');
            $table->foreignId('parent_document_id')->nullable()->constrained('documents')->comment('kad je PDF razdvojen na više dokumenata');
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->foreignId('verified_by')->nullable()->constrained('users');
            $table->timestamp('verified_at')->nullable();
            $table->string('reject_reason')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'status']);
            $table->index(['partner_id', 'number']);
        });

        Schema::create('document_pages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained();
            $table->unsignedSmallInteger('page_no');
            $table->foreignId('file_id')->nullable()->constrained()->comment('izvedena slika stranice, odvojeno od originala');
            $table->unsignedSmallInteger('source_page_no')->nullable();
            $table->smallInteger('rotation')->default(0);
            $table->longText('text')->nullable();
            $table->string('text_source', 20)->nullable(); // pdf_text, ocr
            $table->json('quality_warnings')->nullable(); // blur, cut_edges, glare
            $table->timestamps();
            $table->unique(['document_id', 'page_no']);
        });

        Schema::create('ocr_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained();
            $table->unsignedSmallInteger('page_no')->nullable();
            $table->string('adapter', 40);
            $table->string('tool_version', 60)->nullable();
            $table->string('status', 20)->default('queued'); // queued, leased, done, failed, permanent_failure
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('lease_token', 64)->nullable();
            $table->timestamp('lease_until')->nullable();
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
            $table->index(['status', 'lease_until']);
        });

        // Svako polje: vrijednost, pozicija, pouzdanost, izvor. Nepoznato ostaje null (codex 4.1.2).
        Schema::create('extracted_fields', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained();
            $table->string('field', 60);
            $table->text('value')->nullable();
            $table->decimal('confidence', 5, 4)->nullable();
            $table->unsignedSmallInteger('page_no')->nullable();
            $table->json('bbox')->nullable();
            $table->string('source', 20); // pdf_text, ocr, rules, ai, manual, erp
            $table->boolean('confirmed')->default(false);
            $table->foreignId('confirmed_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['document_id', 'field']);
        });

        Schema::create('document_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained();
            $table->string('linked_type', 120);
            $table->unsignedBigInteger('linked_id');
            $table->string('relation', 30)->default('source'); // source, attachment, related
            $table->timestamps();
            $table->unique(['document_id', 'linked_type', 'linked_id', 'relation']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_links');
        Schema::dropIfExists('extracted_fields');
        Schema::dropIfExists('ocr_jobs');
        Schema::dropIfExists('document_pages');
        Schema::dropIfExists('documents');
        Schema::dropIfExists('files');
    }
};
