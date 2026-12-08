<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ЗУЕС чл. 51, ал. 2: children under 6 pay nothing. Only the day the child turns 6 is kept (no date of birth).
        Schema::table('occupancies', function (Blueprint $table) {
            $table->date('fee_exempt_until')->nullable()->after('valid_to');
        });

        // чл. 51, ал. 5–6: a business with outside visitors pays 3 to 5 times the rate by a reasoned decision of the assembly.
        Schema::table('units', function (Blueprint $table) {
            $table->unsignedTinyInteger('fee_multiplier')->default(1)->after('resident_count_override');
            $table->string('fee_multiplier_note')->nullable()->after('fee_multiplier');
        });

        // чл. 51, ал. 9 / чл. 17, ал. 2, т. 8: the way the costs are split is chosen by the assembly (the default is per person).
        Schema::table('fee_schedules', function (Blueprint $table) {
            $table->string('decision_ref')->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('occupancies', fn (Blueprint $table) => $table->dropColumn('fee_exempt_until'));
        Schema::table('units', fn (Blueprint $table) => $table->dropColumn(['fee_multiplier', 'fee_multiplier_note']));
        Schema::table('fee_schedules', fn (Blueprint $table) => $table->dropColumn('decision_ref'));
    }
};
