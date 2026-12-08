<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ЗУЕС чл. 15, ал. 4: when one person owns more than 51 % of the идеални части, the quorum is 75 %. `quorum_base_bp` keeps the ordinary
        // quorum so it comes back if the ownership changes before the meeting; the owner is kept for the invitation and the protocol.
        Schema::table('assemblies', function (Blueprint $table) {
            $table->unsignedInteger('quorum_base_bp')->nullable()->after('quorum_required_bp');
            $table->foreignUuid('dominant_owner_person_id')->nullable()->after('quorum_base_bp')->constrained('persons')->nullOnDelete();
            $table->decimal('dominant_owner_pct', 7, 4)->nullable()->after('dominant_owner_person_id');
        });
        DB::table('assemblies')->update(['quorum_base_bp' => DB::raw('quorum_required_bp')]);

        // чл. 17, ал. 2, т. 2: removal of an owner, user or occupant from the building — the person it is about does not vote.
        Schema::table('agenda_items', function (Blueprint $table) {
            $table->foreignUuid('affected_person_id')->nullable()->after('related_fee_schedule_id')->constrained('persons')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('agenda_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('affected_person_id');
        });
        Schema::table('assemblies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dominant_owner_person_id');
            $table->dropColumn(['quorum_base_bp', 'dominant_owner_pct']);
        });
    }
};
