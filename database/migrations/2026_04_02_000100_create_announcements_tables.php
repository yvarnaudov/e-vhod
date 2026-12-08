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
        Schema::create('announcements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->nullable()->constrained()->cascadeOnDelete(); // null = every building of the organization
            $table->foreignUuid('entrance_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title');
            $table->text('body');
            $table->boolean('pinned')->default(false);
            $table->dateTime('publish_at')->nullable();   // null = visible immediately
            $table->dateTime('expires_at')->nullable();
            $table->boolean('notify_by_email')->default(false);
            $table->timestamp('emailed_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'building_id', 'publish_at']);
        });

        Schema::create('announcement_reads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('announcement_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('read_at');

            $table->unique(['announcement_id', 'user_id']);
        });

        // New permission `announcements.view`: staff roles that existed before it get it (portal roles are handled separately).
        $now = now();
        $roles = DB::table('roles')->whereIn('key', ['admin', 'manager', 'cashier', 'board'])->pluck('id');
        foreach ($roles as $roleId) {
            DB::table('role_permissions')->insertOrIgnore([
                'id' => (string) Str::uuid(), 'role_id' => $roleId, 'permission' => 'announcements.view', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_permissions')->where('permission', 'announcements.view')->delete();
        Schema::dropIfExists('announcement_reads');
        Schema::dropIfExists('announcements');
    }
};
