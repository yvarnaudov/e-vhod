<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ЗУЕС чл. 19, ал. 2 and 8–9, чл. 23, т. 12а, чл. 12: the terms of the board and of a professional manager's contract, and the yearly assembly.
        // `*_reminded_for` holds the end date a reminder was already sent for, so each end date is reminded about once and a new date re-arms it.
        Schema::table('building_officers', function (Blueprint $table) {
            $table->date('reminded_for')->nullable()->after('valid_to');
        });

        Schema::table('buildings', function (Blueprint $table) {
            $table->date('manager_contract_from')->nullable()->after('professional_manager');
            $table->date('manager_contract_to')->nullable()->after('manager_contract_from');
            $table->date('manager_contract_reminded_for')->nullable()->after('manager_contract_to');
            $table->date('assembly_reminded_for')->nullable()->after('manager_contract_reminded_for');
        });
    }

    public function down(): void
    {
        Schema::table('buildings', fn (Blueprint $table) => $table->dropColumn(['manager_contract_from', 'manager_contract_to', 'manager_contract_reminded_for', 'assembly_reminded_for']));
        Schema::table('building_officers', fn (Blueprint $table) => $table->dropColumn('reminded_for'));
    }
};
