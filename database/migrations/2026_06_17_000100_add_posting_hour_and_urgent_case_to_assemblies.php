<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ЗУЕС чл. 13, ал. 1: the date AND the hour of posting are written on the invitation (and a record is made of it);
        // in an urgent case (неотложен случай) the invitation may be posted 24 hours before instead of 7 days.
        Schema::table('assemblies', function (Blueprint $table) {
            $table->dateTime('invitation_posted_at')->nullable()->change();
            $table->text('urgent_reason')->nullable()->after('invitation_posted_at');
        });
    }

    public function down(): void
    {
        Schema::table('assemblies', function (Blueprint $table) {
            $table->dropColumn('urgent_reason');
            $table->date('invitation_posted_at')->nullable()->change();
        });
    }
};
