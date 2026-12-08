<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ЗУЕС чл. 16, ал. 1: the assembly may also be held online, by a video conference that guarantees the identity of the participants.
        // The link is printed in the invitation and shown to owners; the note holds what is needed to get in (meeting number, passcode, a phone line).
        Schema::table('assemblies', function (Blueprint $table) {
            $table->string('meeting_url', 500)->nullable()->after('location');
            $table->string('meeting_note')->nullable()->after('meeting_url');
        });

        // Who established the identity of an online participant, when, and how (it goes in the protocol).
        Schema::table('assembly_attendances', function (Blueprint $table) {
            $table->dateTime('identity_verified_at')->nullable()->after('recorded_via');
            $table->foreignUuid('identity_verified_by')->nullable()->after('identity_verified_at')->constrained('users')->nullOnDelete();
            $table->string('identity_note')->nullable()->after('identity_verified_by');
        });
    }

    public function down(): void
    {
        Schema::table('assembly_attendances', function (Blueprint $table) {
            $table->dropConstrainedForeignId('identity_verified_by');
            $table->dropColumn(['identity_verified_at', 'identity_note']);
        });
        Schema::table('assemblies', fn (Blueprint $table) => $table->dropColumn(['meeting_url', 'meeting_note']));
    }
};
