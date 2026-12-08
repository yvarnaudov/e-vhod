<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The whole the quorum and the majorities are counted against is the sum of the units' идеални части — it is no longer typed in.
        // A closed assembly keeps the figure it was decided with, so a later correction of a unit does not change an old protocol.
        Schema::table('assemblies', function (Blueprint $table) {
            $table->decimal('total_ideal_parts', 14, 6)->nullable()->after('quorum_reached_pct');
        });
        DB::table('assemblies')->where('status', 'closed')->update([
            'total_ideal_parts' => DB::raw('(select b.total_ideal_parts from buildings b where b.id = assemblies.building_id)'),
        ]);

        // The number of entrances and floors are the building's entrances (each with its own floors), not a figure of the building.
        Schema::table('buildings', function (Blueprint $table) {
            $table->dropColumn(['floors_count', 'entrances_count', 'total_ideal_parts']);
        });
    }

    public function down(): void
    {
        Schema::table('buildings', function (Blueprint $table) {
            $table->unsignedSmallInteger('floors_count')->nullable()->after('postal_code');
            $table->unsignedSmallInteger('entrances_count')->nullable()->after('floors_count');
            $table->decimal('total_ideal_parts', 14, 6)->default(100)->after('entrances_count');
        });
        DB::table('buildings')->update([
            'total_ideal_parts' => DB::raw('coalesce((select sum(u.ideal_parts) from units u where u.building_id = buildings.id and u.deleted_at is null), 100)'),
        ]);

        Schema::table('assemblies', fn (Blueprint $table) => $table->dropColumn('total_ideal_parts'));
    }
};
