<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ЗУЕС чл. 52–53: every building has a technical passport that the chair keeps without limit; its measures and instructions bind the owners,
        // and within 3 months of its issue the assembly decides how they are carried out (the money, the share of each owner, the term).
        Schema::create('technical_passports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained()->cascadeOnDelete();
            $table->date('issued_on')->nullable();
            $table->string('issued_by')->nullable();      // who made it
            $table->string('number', 100)->nullable();
            $table->string('decision_ref')->nullable();   // the decision of the assembly on carrying out the measures (чл. 53, ал. 2–3)
            $table->date('reminded_for')->nullable();     // the date the decision was reminded about
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique('building_id');
        });

        Schema::create('passport_measures', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('passport_id')->constrained('technical_passports')->cascadeOnDelete();
            $table->text('description');
            $table->date('deadline')->nullable();
            $table->bigInteger('estimated_cost_minor')->nullable();
            $table->string('status', 10)->default('open'); // open | done
            $table->date('done_on')->nullable();
            $table->foreignUuid('expense_id')->nullable()->constrained('expenses')->nullOnDelete();
            $table->date('reminded_for')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'building_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passport_measures');
        Schema::dropIfExists('technical_passports');
    }
};
