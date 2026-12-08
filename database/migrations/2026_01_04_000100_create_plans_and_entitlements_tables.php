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
        Schema::create('plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code')->unique();
            $table->string('name');
            $table->unsignedBigInteger('price_minor')->nullable(); // undecided yet
            $table->char('currency', 3)->default('EUR');
            $table->string('interval', 10)->default('month');
            $table->string('billing_unit', 10)->default('tenant'); // tenant | building
            $table->boolean('is_public')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('plan_entitlements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('plan_id')->constrained()->cascadeOnDelete();
            $table->string('key');
            $table->json('value')->nullable(); // bool for features, int for limits, null = unlimited
            $table->timestamps();

            $table->unique(['plan_id', 'key']);
        });

        Schema::create('tenant_entitlement_overrides', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('key');
            $table->json('value')->nullable();
            $table->string('reason')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'key']);
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->foreignUuid('plan_id')->nullable()->after('status')->constrained('plans')->restrictOnDelete();
            $table->string('subscription_status', 20)->nullable()->after('plan_id');
        });

        // Placeholder plans: change the numbers in the database / super-admin, never in code.
        $free = (string) Str::uuid();
        $paid = (string) Str::uuid();
        $now = now();

        DB::table('plans')->insert([
            ['id' => $free, 'code' => 'free', 'name' => 'Безплатен', 'billing_unit' => 'tenant', 'sort' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['id' => $paid, 'code' => 'paid', 'name' => 'Платен', 'billing_unit' => 'building', 'sort' => 2, 'created_at' => $now, 'updated_at' => $now],
        ]);

        $rows = [];
        foreach ([
            $free => ['max_buildings' => 1, 'feature.reports_pdf' => false, 'feature.portal' => false, 'max_portal_users' => 0],
            $paid => ['max_buildings' => null, 'feature.reports_pdf' => true, 'feature.portal' => true, 'max_portal_users' => null],
        ] as $planId => $values) {
            foreach ($values as $key => $value) {
                $rows[] = ['id' => (string) Str::uuid(), 'plan_id' => $planId, 'key' => $key, 'value' => json_encode($value), 'created_at' => $now, 'updated_at' => $now];
            }
        }
        DB::table('plan_entitlements')->insert($rows);

        DB::table('tenants')->whereNull('plan_id')->update(['plan_id' => $free]);
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plan_id');
            $table->dropColumn('subscription_status');
        });
        Schema::dropIfExists('tenant_entitlement_overrides');
        Schema::dropIfExists('plan_entitlements');
        Schema::dropIfExists('plans');
    }
};
