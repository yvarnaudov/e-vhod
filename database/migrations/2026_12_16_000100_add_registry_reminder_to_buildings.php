<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The stage of the registry deadline last reminded of (DutyReminders): the deadline, a week before it, or the day after it.
        Schema::table('buildings', function (Blueprint $table) {
            $table->date('registry_reminded_for')->nullable()->after('registry_submitted_no');
        });
    }

    public function down(): void
    {
        Schema::table('buildings', fn (Blueprint $table) => $table->dropColumn('registry_reminded_for'));
    }
};
