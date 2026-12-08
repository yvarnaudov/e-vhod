<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The name the merchant is listed under at ePay / on the EasyPay desk: the payer picks it, then types the number.
        Schema::table('epay_merchants', function (Blueprint $table) {
            $table->string('display_name', 120)->nullable()->after('merchant_id');
        });
    }

    public function down(): void
    {
        Schema::table('epay_merchants', fn (Blueprint $table) => $table->dropColumn('display_name'));
    }
};
