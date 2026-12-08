<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ЗУЕС чл. 47е: the board (управителят) is entered in the register of the етажна собственост through the municipality,
        // which gives the building an identification code. чл. 13, ал. 7: the board's registered e-mail is written on every invitation.
        Schema::table('buildings', function (Blueprint $table) {
            $table->string('cadastre_id', 50)->nullable()->after('postal_code');   // идентификатор на сградата
            $table->string('board_email')->nullable()->after('cadastre_id');       // the e-mail registered for the board (управителя)
            $table->string('registry_code', 50)->nullable()->after('board_email'); // идентификационен код, given by the municipality
            $table->date('registered_on')->nullable()->after('registry_code');     // when the board was last entered or changed in the register
            $table->boolean('professional_manager')->default(false)->after('registered_on'); // managed by a professional manager under чл. 19, ал. 8
        });
    }

    public function down(): void
    {
        Schema::table('buildings', fn (Blueprint $table) => $table->dropColumn(['cadastre_id', 'board_email', 'registry_code', 'registered_on', 'professional_manager']));
    }
};
