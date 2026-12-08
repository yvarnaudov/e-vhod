<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // `restricted` says whether the member is limited to the buildings in membership_buildings. It is a flag, not
        // "empty = all", so a restricted member whose buildings were all deleted sees nothing instead of everything.
        Schema::table('tenant_memberships', function (Blueprint $table) {
            $table->boolean('restricted')->default(false);
        });

        Schema::create('membership_buildings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('membership_id')->constrained('tenant_memberships')->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['membership_id', 'building_id']);
            $table->index(['tenant_id', 'building_id']);
        });

        // The scope chosen when inviting, applied when the invitation is accepted.
        Schema::table('invitations', function (Blueprint $table) {
            $table->boolean('restricted')->default(false);
            $table->json('building_ids')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invitations', fn (Blueprint $table) => $table->dropColumn(['restricted', 'building_ids']));
        Schema::dropIfExists('membership_buildings');
        Schema::table('tenant_memberships', fn (Blueprint $table) => $table->dropColumn('restricted'));
    }
};
