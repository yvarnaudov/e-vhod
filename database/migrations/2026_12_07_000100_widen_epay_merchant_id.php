<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The КИН is ePay's client number: ten digits in the live system, "D" and ten digits on demo.epay.bg — not the eight assumed at first.
        Schema::table('epay_merchants', function (Blueprint $table) {
            $table->string('merchant_id', 16)->change();
        });
    }

    public function down(): void
    {
        Schema::table('epay_merchants', function (Blueprint $table) {
            $table->string('merchant_id', 8)->change();
        });
    }
};
