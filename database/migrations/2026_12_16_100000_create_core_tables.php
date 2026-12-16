<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('short_name', 40)->nullable();
            $table->string('tax_id', 20)->nullable()->comment('JIB');
            $table->string('vat_id', 20)->nullable()->comment('PDV broj');
            $table->string('address')->nullable();
            $table->string('country', 2)->default('BA');
            $table->string('base_currency', 3)->default('BAM');
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('organization_id')->nullable()->after('id')->constrained();
            $table->boolean('is_active')->default(true)->after('password');
            $table->string('job_title', 80)->nullable()->after('is_active');
            $table->timestamp('last_login_at')->nullable();
        });

        // Postavke su verzionisane: nova vrijednost je novi red, aktivna je posljednja po valid_from.
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->nullable()->constrained();
            $table->string('key', 100);
            $table->json('value');
            $table->timestamp('valid_from');
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->string('reason')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'key', 'valid_from']);
        });

        Schema::create('audit_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->nullable()->constrained();
            $table->foreignId('user_id')->nullable()->constrained();
            $table->string('action', 60);
            $table->string('auditable_type', 120)->nullable();
            $table->unsignedBigInteger('auditable_id')->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('reason')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamp('created_at');
            $table->index(['auditable_type', 'auditable_id']);
            $table->index(['user_id', 'created_at']);
        });

        // Idempotentnost poslova: isti ulaz (hash) se ne obrađuje dvaput.
        Schema::create('job_runs', function (Blueprint $table) {
            $table->id();
            $table->string('type', 80);
            $table->string('input_hash', 64);
            $table->string('status', 20)->default('pending'); // pending, running, done, failed, permanent_failure
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->json('result')->nullable();
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['type', 'input_hash']);
        });

        Schema::create('exports_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('subject', 80);
            $table->json('filters')->nullable();
            $table->unsignedInteger('row_count')->default(0);
            $table->boolean('sensitive')->default(false);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exports_log');
        Schema::dropIfExists('job_runs');
        Schema::dropIfExists('audit_log');
        Schema::dropIfExists('settings');
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('organization_id');
            $table->dropColumn(['is_active', 'job_title', 'last_login_at']);
        });
        Schema::dropIfExists('organizations');
    }
};
