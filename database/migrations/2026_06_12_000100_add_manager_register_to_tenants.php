<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ЗУЕС чл. 47б–47в: a professional manager (търговец) must be entered in the ministry's register (certificate valid up to 5 years)
        // and keep a «Професионална отговорност» insurance renewed every year.
        Schema::table('tenants', function (Blueprint $table) {
            $table->boolean('is_professional_manager')->default(false)->after('vat_number');
            $table->string('manager_register_number', 50)->nullable()->after('is_professional_manager');
            $table->date('manager_register_valid_to')->nullable()->after('manager_register_number');
            $table->date('manager_insurance_valid_to')->nullable()->after('manager_register_valid_to');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn(['is_professional_manager', 'manager_register_number', 'manager_register_valid_to', 'manager_insurance_valid_to']);
        });
    }
};
