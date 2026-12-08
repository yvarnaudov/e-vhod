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
        // Append-only journal of changes to important records. No FK on user/auditable: the entry must outlive both.
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->uuid('user_id')->nullable();
            $table->string('user_name')->nullable(); // snapshot, so the entry stays readable if the account is removed
            $table->string('action', 40); // created | updated | deleted | or a named action (permissions_changed, person_anonymised…)
            $table->string('auditable_type', 40);
            $table->uuid('auditable_id')->nullable();
            $table->string('label')->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'created_at']);
            $table->index(['tenant_id', 'auditable_type', 'auditable_id']);
            $table->index(['tenant_id', 'user_id']);
        });

        Schema::table('persons', function (Blueprint $table) {
            $table->timestamp('anonymised_at')->nullable()->after('gdpr_consent_at');
        });

        // New permission `privacy.manage` (export / anonymise people): administrators that existed before it get it.
        $now = now();
        foreach (DB::table('roles')->where('key', 'admin')->pluck('id') as $roleId) {
            DB::table('role_permissions')->insertOrIgnore([
                'id' => (string) Str::uuid(), 'role_id' => $roleId, 'permission' => 'privacy.manage', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_permissions')->where('permission', 'privacy.manage')->delete();
        Schema::table('persons', fn (Blueprint $table) => $table->dropColumn('anonymised_at'));
        Schema::dropIfExists('audit_logs');
    }
};
