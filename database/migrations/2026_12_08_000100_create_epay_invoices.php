<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // «Плати с ePay» from the portal (ePay WEB API): we send the owner to ePay with a signed bill for what the unit owes,
        // ePay tells us later whether it was paid. One row per bill; the number is ePay's INVOICE.
        Schema::create('epay_invoices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('epay_merchant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('unit_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained()->nullOnDelete();
            // Unique across the whole system, not only per merchant: ePay's notification names the bill but not the merchant.
            $table->unsignedBigInteger('number')->unique();
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3);
            $table->string('description', 100);
            $table->timestamp('expires_at');
            $table->string('status', 10)->default('pending'); // pending | paid | denied | expired
            $table->timestamp('paid_at')->nullable();
            $table->string('stan', 6)->nullable();
            $table->string('bcode', 6)->nullable();
            $table->foreignUuid('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['unit_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('epay_invoices');
    }
};
