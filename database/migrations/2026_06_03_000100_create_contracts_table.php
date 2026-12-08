<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contracts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->string('subject');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();              // open-ended contracts never expire
            $table->bigInteger('amount_minor')->nullable();   // per period, informative
            $table->char('currency', 3)->default('EUR');
            $table->unsignedSmallInteger('renewal_notice_days')->default(30);
            $table->text('notes')->nullable();
            $table->date('reminded_for')->nullable();          // the end date the reminder went out for; a renewal (new end date) re-arms it
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'building_id']);
            $table->index(['tenant_id', 'ends_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contracts');
    }
};
