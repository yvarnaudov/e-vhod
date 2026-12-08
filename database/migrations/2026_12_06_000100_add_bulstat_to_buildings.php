<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The етажна собственост's own code in the БУЛСТАТ register (9 or 13 digits) — not the managing firm's ЕИК.
        // ePay registers the building as a merchant under it; a bank asks for it to open the building's account.
        Schema::table('buildings', function (Blueprint $table) {
            $table->string('bulstat', 13)->nullable()->after('cadastre_id');
        });
    }

    public function down(): void
    {
        Schema::table('buildings', fn (Blueprint $table) => $table->dropColumn('bulstat'));
    }
};
