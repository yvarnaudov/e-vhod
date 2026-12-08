<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('funds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('kind', 20);
            $table->bigInteger('opening_balance_minor')->default(0);
            $table->char('currency', 3)->default('EUR');
            $table->timestamps();

            $table->index(['tenant_id', 'building_id']);
        });

        Schema::create('fee_schedules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('fund_id')->constrained('funds')->restrictOnDelete();
            $table->string('name');
            $table->string('kind', 30);
            $table->string('calc_method', 30);
            $table->bigInteger('amount_minor');
            $table->string('frequency', 20);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->unsignedTinyInteger('due_day')->default(10);
            $table->string('applies_to', 20)->default('all_units');
            $table->json('target_ids')->nullable(); // unit ids or unit type ids, depending on applies_to
            $table->boolean('active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'building_id']);
        });

        Schema::create('charges', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('unit_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('fee_schedule_id')->nullable()->constrained('fee_schedules')->nullOnDelete();
            $table->char('period', 7); // YYYY-MM
            $table->string('description');
            $table->bigInteger('amount_minor');
            $table->char('currency', 3)->default('EUR');
            $table->date('due_date');
            $table->string('status', 10)->default('open');
            $table->bigInteger('paid_minor')->default(0); // maintained by payment allocation
            $table->string('void_reason')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();

            // Makes generation idempotent: one charge per unit, schedule and period.
            $table->unique(['unit_id', 'fee_schedule_id', 'period']);
            $table->index(['tenant_id', 'building_id', 'period']);
            $table->index(['tenant_id', 'unit_id', 'status']);
        });

        // Existing buildings get their two default funds.
        $now = now();
        foreach (DB::table('buildings')->get(['id', 'tenant_id']) as $building) {
            DB::table('funds')->insert([
                ['id' => (string) Str::uuid(), 'tenant_id' => $building->tenant_id, 'building_id' => $building->id, 'name' => 'Текущ фонд', 'kind' => 'maintenance', 'created_at' => $now, 'updated_at' => $now],
                ['id' => (string) Str::uuid(), 'tenant_id' => $building->tenant_id, 'building_id' => $building->id, 'name' => 'Ремонт и обновяване', 'kind' => 'repair', 'created_at' => $now, 'updated_at' => $now],
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('charges');
        Schema::dropIfExists('fee_schedules');
        Schema::dropIfExists('funds');
    }
};
