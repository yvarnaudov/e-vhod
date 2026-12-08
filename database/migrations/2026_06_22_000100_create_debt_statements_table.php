<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ЗУЕС чл. 23, ал. 1, т. 12: on request the board issues to the owners a document for the presence or absence of debts to the етажна собственост.
        // What was issued is kept as it was said that day: the number, the date and the unpaid charges.
        Schema::create('debt_statements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('unit_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('seq');
            $table->string('number', 20);
            $table->date('issued_on');
            $table->string('requested_by')->nullable();
            $table->bigInteger('outstanding_minor');
            $table->bigInteger('overdue_minor');
            $table->bigInteger('credit_minor')->default(0);
            $table->boolean('has_debts');
            $table->json('lines');
            $table->foreignUuid('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'year', 'seq']);
            $table->index(['tenant_id', 'unit_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('debt_statements');
    }
};
