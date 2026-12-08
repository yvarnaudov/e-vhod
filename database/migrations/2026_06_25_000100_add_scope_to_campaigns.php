<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A campaign may be for one entrance (a building managed by entrances, ЗУЕС чл. 8, ал. 2) or for chosen units. ЗУЕС чл. 48, ал. 3 shares repair costs
        // between ALL owners by their идеални части, so anything but «all units» needs the decision that stands behind it.
        Schema::table('campaigns', function (Blueprint $table) {
            $table->string('applies_to', 20)->default('all_units')->after('calc_method'); // all_units | entrances | units
            $table->json('target_ids')->nullable()->after('applies_to');                   // entrance ids or unit ids
            $table->string('decision_ref')->nullable()->after('assembly_id');              // the decision of the assembly, when it is not entered as an assembly
        });
    }

    public function down(): void
    {
        Schema::table('campaigns', fn (Blueprint $table) => $table->dropColumn(['applies_to', 'target_ids', 'decision_ref']));
    }
};
