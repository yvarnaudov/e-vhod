<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained()->cascadeOnDelete();
            $table->string('bank_name');
            $table->string('iban', 34);
            $table->string('bic', 11)->nullable();
            $table->string('account_holder');
            $table->char('currency', 3)->default('EUR');
            $table->boolean('is_default')->default(false);
            $table->bigInteger('opening_balance_minor')->default(0);
            $table->date('opening_balance_on')->nullable();
            $table->string('parser_key', 30)->default('generic_csv');
            $table->timestamps();

            $table->unique(['tenant_id', 'iban']);
            $table->index(['tenant_id', 'building_id']);
        });

        Schema::create('bank_import_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('bank_account_id')->constrained()->cascadeOnDelete();
            $table->string('filename');
            $table->string('format', 20);
            $table->foreignUuid('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('rows_total')->default(0);
            $table->unsignedInteger('rows_new')->default(0);
            $table->unsignedInteger('rows_duplicate')->default(0);
            $table->unsignedInteger('rows_error')->default(0);
            $table->timestamps();
        });

        Schema::create('bank_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('bank_account_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('import_batch_id')->nullable()->constrained('bank_import_batches')->nullOnDelete();
            $table->date('booked_on');
            $table->bigInteger('amount_minor'); // + incoming, - outgoing
            $table->char('currency', 3)->default('EUR');
            $table->string('counterparty_name')->nullable();
            $table->string('counterparty_iban', 34)->nullable();
            $table->string('reference', 500)->nullable();
            $table->string('external_id')->nullable();
            $table->char('fingerprint', 64);
            $table->string('status', 10)->default('unmatched'); // unmatched | matched | ignored
            $table->uuid('matched_payment_id')->nullable();
            $table->uuid('matched_expense_id')->nullable();
            $table->timestamps();

            // Re-importing a file must not create the same row twice.
            $table->unique(['bank_account_id', 'fingerprint']);
            $table->index(['tenant_id', 'bank_account_id', 'booked_on']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignUuid('bank_account_id')->nullable()->after('method')->constrained('bank_accounts')->nullOnDelete();
            $table->foreignUuid('bank_transaction_id')->nullable()->after('bank_account_id')->constrained('bank_transactions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bank_transaction_id');
            $table->dropConstrainedForeignId('bank_account_id');
        });
        Schema::dropIfExists('bank_transactions');
        Schema::dropIfExists('bank_import_batches');
        Schema::dropIfExists('bank_accounts');
    }
};
