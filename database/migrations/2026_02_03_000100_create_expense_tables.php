<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const DEFAULT_CATEGORIES = [
        'Ток за общи части', 'Вода за общи части', 'Асансьор — поддръжка', 'Асансьор — ток', 'Почистване',
        'Ремонт', 'Застраховка', 'Възнаграждение на домоуправител', 'Банкови такси', 'Други',
    ];

    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('eik', 20)->nullable();
            $table->string('contact_person')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('address')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'name']);
        });

        Schema::create('expense_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();

            $table->unique(['tenant_id', 'name']);
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('fund_id')->constrained('funds')->restrictOnDelete();
            $table->foreignUuid('category_id')->constrained('expense_categories')->restrictOnDelete();
            $table->foreignUuid('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->bigInteger('amount_minor');
            $table->char('currency', 3)->default('EUR');
            $table->date('incurred_on');
            $table->date('paid_on')->nullable();
            $table->string('document_number')->nullable();
            $table->text('description')->nullable();
            $table->string('status', 10); // draft | approved | paid | void
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->string('attachment_path')->nullable();
            $table->string('attachment_name')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'building_id', 'incurred_on']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('fund_transfers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('from_fund_id')->constrained('funds')->restrictOnDelete();
            $table->foreignUuid('to_fund_id')->constrained('funds')->restrictOnDelete();
            $table->bigInteger('amount_minor');
            $table->date('occurred_on');
            $table->string('reason');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Existing tenants get the default categories.
        $now = now();
        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            foreach (self::DEFAULT_CATEGORIES as $name) {
                DB::table('expense_categories')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'name' => $name, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fund_transfers');
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('expense_categories');
        Schema::dropIfExists('suppliers');
    }
};
