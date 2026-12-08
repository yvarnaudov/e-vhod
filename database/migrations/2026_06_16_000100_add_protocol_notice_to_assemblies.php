<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ЗУЕС чл. 16, ал. 7: the notice that the protocol is ready is posted at the entrance, and a record is made of the date, hour and place
        // by the chair and one owner, user or occupant. The terms for contesting the protocol (ал. 9) and the decisions (чл. 40) run from it.
        Schema::table('assemblies', function (Blueprint $table) {
            $table->dateTime('protocol_notice_posted_at')->nullable()->after('closed_at');
            $table->string('protocol_notice_place')->nullable()->after('protocol_notice_posted_at');
            $table->string('protocol_notice_witness')->nullable()->after('protocol_notice_place');
        });
    }

    public function down(): void
    {
        Schema::table('assemblies', fn (Blueprint $table) => $table->dropColumn(['protocol_notice_posted_at', 'protocol_notice_place', 'protocol_notice_witness']));
    }
};
