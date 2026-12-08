<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What was handed in at the municipality and under which incoming number, before the municipality gave the code back.
        Schema::table('buildings', function (Blueprint $table) {
            $table->date('registry_submitted_on')->nullable()->after('registered_on');
            $table->string('registry_submitted_no', 50)->nullable()->after('registry_submitted_on');
        });

        // The kind of meeting the agenda was made from (the election of the board, whose protocol goes to the municipality).
        Schema::table('assemblies', function (Blueprint $table) {
            $table->string('template', 30)->nullable()->after('type');
        });
    }

    public function down(): void
    {
        Schema::table('buildings', fn (Blueprint $table) => $table->dropColumn(['registry_submitted_on', 'registry_submitted_no']));
        Schema::table('assemblies', fn (Blueprint $table) => $table->dropColumn('template'));
    }
};
