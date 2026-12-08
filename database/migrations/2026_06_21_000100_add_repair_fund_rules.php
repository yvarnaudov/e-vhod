<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The national minimum wage: the monthly contribution to the fund «Ремонт и обновяване» is at least 1 % of it (ЗУЕС чл. 50, ал. 2, т. 1).
        // It changes every year and belongs to the platform, not to an organization.
        Schema::create('platform_settings', function (Blueprint $table) {
            $table->string('key', 60)->primary();
            $table->json('value')->nullable();
            $table->timestamps();
        });

        // чл. 50, ал. 5: the money of the fund is spent on the strength of a decision of the assembly; an urgent repair (чл. 49, ал. 1) is paid at once
        // by the board and the assembly confirms it afterwards.
        Schema::table('expenses', function (Blueprint $table) {
            $table->string('decision_ref')->nullable()->after('description');
            $table->boolean('urgent_repair')->default(false)->after('decision_ref');
        });

        // чл. 50, ал. 3: the account of the fund is a special-purpose account in the name of the етажна собственост or of the association.
        Schema::table('bank_accounts', function (Blueprint $table) {
            $table->string('holder_kind', 20)->nullable()->after('account_holder');
        });
    }

    public function down(): void
    {
        Schema::table('bank_accounts', fn (Blueprint $table) => $table->dropColumn('holder_kind'));
        Schema::table('expenses', fn (Blueprint $table) => $table->dropColumn(['decision_ref', 'urgent_repair']));
        Schema::dropIfExists('platform_settings');
    }
};
