<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erp_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->string('code', 30)->unique(); // pantheon
            $table->string('name');
            $table->string('driver', 30); // file, api, connector
            $table->text('config_encrypted')->nullable();
            $table->unsignedBigInteger('last_sequence')->default(0);
            $table->timestamp('last_package_at')->nullable();
            $table->timestamp('last_reliable_cutoff')->nullable();
            $table->timestamps();
        });

        Schema::create('erp_packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('erp_source_id')->constrained();
            $table->string('package_id', 80);
            $table->unsignedBigInteger('sequence');
            $table->string('checksum', 64);
            $table->unsignedInteger('record_count')->default(0);
            $table->string('status', 20)->default('received'); // received, applied, failed, duplicate
            $table->text('error')->nullable();
            $table->timestamp('received_at');
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();
            $table->unique(['erp_source_id', 'package_id']);
        });

        Schema::create('erp_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('erp_package_id')->constrained();
            $table->foreignId('erp_source_id')->constrained();
            $table->string('entity', 40); // partner, invoice_in, invoice_out, invoice_line, open_item, advance, receipt, fx_rate, period_lock, gl_summary
            $table->string('source_id', 80);
            $table->string('source_version', 40)->nullable();
            $table->timestamp('source_modified_at')->nullable();
            $table->string('checksum', 64);
            $table->json('payload');
            $table->string('mapped_type', 120)->nullable();
            $table->unsignedBigInteger('mapped_id')->nullable();
            $table->string('map_status', 20)->default('pending'); // pending, mapped, discrepancy, ignored
            $table->timestamps();
            $table->unique(['erp_source_id', 'entity', 'source_id', 'checksum'], 'erp_records_identity');
        });

        Schema::create('erp_discrepancies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('erp_source_id')->constrained();
            $table->foreignId('erp_record_id')->nullable()->constrained();
            $table->string('subject_type', 120)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('field', 60)->nullable();
            $table->text('app_value')->nullable();
            $table->text('erp_value')->nullable();
            $table->string('status', 20)->default('open'); // open, resolved, accepted
            $table->foreignId('resolved_by')->nullable()->constrained('users');
            $table->string('resolution')->nullable();
            $table->timestamps();
        });

        Schema::create('period_locks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->date('period_start');
            $table->date('period_end');
            $table->string('source', 20); // erp, accountant
            $table->foreignId('locked_by')->nullable()->constrained('users');
            $table->timestamp('locked_at');
            $table->timestamps();
            $table->unique(['organization_id', 'period_start']);
        });

        Schema::create('mail_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->string('mailbox');
            $table->string('message_id')->comment('Message-ID zaglavlja');
            $table->string('provider_id')->nullable()->comment('ID poruke kod provajdera');
            $table->string('from_address')->nullable();
            $table->string('subject', 500)->nullable();
            $table->timestamp('received_at')->nullable();
            $table->string('classification', 20)->default('unknown'); // statement, invoice, other, unknown
            $table->string('status', 20)->default('new'); // new, processed, ignored, failed
            $table->text('error')->nullable();
            $table->timestamps();
            $table->unique(['mailbox', 'message_id']);
        });

        Schema::create('mail_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mail_message_id')->constrained();
            $table->string('name');
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->foreignId('file_id')->nullable()->constrained();
            $table->string('status', 20)->default('new'); // new, quarantined, processed, skipped
            $table->timestamps();
        });

        Schema::create('integration_health', function (Blueprint $table) {
            $table->id();
            $table->string('integration', 40)->unique(); // mail_ingest, erp_pantheon, ocr_worker, bank_nlb, bank_asa
            $table->string('status', 20)->default('unknown'); // ok, warning, error, unknown, disabled
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->string('message')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_health');
        Schema::dropIfExists('mail_attachments');
        Schema::dropIfExists('mail_messages');
        Schema::dropIfExists('period_locks');
        Schema::dropIfExists('erp_discrepancies');
        Schema::dropIfExists('erp_records');
        Schema::dropIfExists('erp_packages');
        Schema::dropIfExists('erp_sources');
    }
};
