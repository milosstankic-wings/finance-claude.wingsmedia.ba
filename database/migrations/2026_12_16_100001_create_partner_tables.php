<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->string('name');
            $table->string('normalized_name')->index();
            $table->string('tax_id', 20)->nullable()->comment('JIB');
            $table->string('vat_id', 20)->nullable();
            $table->string('country', 2)->nullable();
            $table->string('address')->nullable();
            $table->string('email')->nullable();
            $table->boolean('is_supplier')->default(false);
            $table->boolean('is_customer')->default(false);
            $table->string('default_currency', 3)->nullable();
            $table->unsignedSmallInteger('payment_terms_days')->nullable();
            $table->string('erp_source_id', 80)->nullable()->index();
            $table->foreignId('owner_user_id')->nullable()->constrained('users')->comment('odgovorna osoba, npr. Marko za kupce');
            $table->timestamps();
            $table->unique(['organization_id', 'tax_id']);
        });

        // Računi dobavljača su verzionisani; promjena računa blokira odobrenje do nezavisne provjere (codex 4.1.5).
        Schema::create('partner_bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->constrained();
            $table->string('iban', 40)->nullable();
            $table->string('account_number', 40)->nullable();
            $table->string('bank_name')->nullable();
            $table->string('currency', 3)->nullable();
            $table->string('status', 20)->default('unverified'); // unverified, verified, replaced, rejected
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('source_document_id')->nullable();
            $table->foreignId('entered_by')->nullable()->constrained('users');
            $table->foreignId('verified_by')->nullable()->constrained('users');
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->index(['partner_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_bank_accounts');
        Schema::dropIfExists('partners');
    }
};
