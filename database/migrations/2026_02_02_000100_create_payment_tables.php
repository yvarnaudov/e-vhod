<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('unit_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('payer_person_id')->nullable()->constrained('persons')->nullOnDelete();
            $table->bigInteger('amount_minor');
            $table->bigInteger('unallocated_minor')->default(0); // advance payment (аванс) not yet applied to a charge
            $table->char('currency', 3)->default('EUR');
            $table->string('method', 20);
            $table->date('received_on');
            $table->string('receipt_number', 20);
            $table->string('reference')->nullable();
            $table->text('note')->nullable();
            $table->foreignUuid('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->foreignUuid('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'receipt_number']);
            $table->index(['tenant_id', 'unit_id']);
            $table->index(['tenant_id', 'building_id', 'received_on']);
        });

        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('payment_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('charge_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('amount_minor');
            $table->timestamps();

            $table->index(['tenant_id', 'charge_id']);
        });

        Schema::create('payment_sequences', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('last')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'year']);
        });

        // Append-only ledger: the single source for fund balances and the cash book.
        Schema::create('fund_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('fund_id')->constrained('funds')->cascadeOnDelete();
            $table->string('direction', 3); // in | out
            $table->bigInteger('amount_minor'); // always positive
            $table->date('occurred_on');
            $table->string('source_type', 40);
            $table->uuid('source_id')->nullable();
            $table->string('description')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'fund_id', 'occurred_on']);
            $table->index(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fund_transactions');
        Schema::dropIfExists('payment_sequences');
        Schema::dropIfExists('payment_allocations');
        Schema::dropIfExists('payments');
    }
};
