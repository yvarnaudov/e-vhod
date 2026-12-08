<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ЗУЕС чл. 17а: the assembly may decide that some points (чл. 17, ал. 2, т. 3–6) are also voted by those who cannot attend, with a signed
        // declaration (on paper, or with a qualified e-signature) handed in within 7 days after the meeting.
        Schema::table('agenda_items', function (Blueprint $table) {
            $table->boolean('non_attendance')->default(false)->after('also_by_objects');
        });

        Schema::table('assemblies', function (Blueprint $table) {
            $table->boolean('non_attendance_voting')->default(false)->after('urgent_reason');
            $table->date('non_attendance_ends_on')->nullable()->after('non_attendance_voting'); // the last day declarations are accepted
            $table->dateTime('meeting_ended_at')->nullable()->after('held_at');                  // the meeting itself is over; only declarations still arrive
        });

        Schema::create('absentee_declarations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('assembly_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('unit_id')->constrained()->cascadeOnDelete();
            $table->string('signer_name');                       // the three names in the declaration (чл. 17а, ал. 4)
            $table->string('form', 12);                          // paper | electronic
            $table->string('document_ref');                      // number or description of the declaration; a copy goes with the protocol
            $table->date('received_on');
            $table->foreignUuid('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['assembly_id', 'unit_id']);
        });

        Schema::table('votes', function (Blueprint $table) {
            $table->foreignUuid('declaration_id')->nullable()->after('recorded_via')->constrained('absentee_declarations')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('votes', fn (Blueprint $table) => $table->dropConstrainedForeignId('declaration_id'));
        Schema::dropIfExists('absentee_declarations');
        Schema::table('assemblies', fn (Blueprint $table) => $table->dropColumn(['non_attendance_voting', 'non_attendance_ends_on', 'meeting_ended_at']));
        Schema::table('agenda_items', fn (Blueprint $table) => $table->dropColumn('non_attendance'));
    }
};
