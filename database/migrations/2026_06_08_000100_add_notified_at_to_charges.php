<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // When the owners' accounts were told about a charge (the "new charges" digest). Existing charges count as told,
        // so rolling this out does not announce a whole year of old charges.
        Schema::table('charges', fn (Blueprint $table) => $table->timestamp('notified_at')->nullable());
        DB::table('charges')->update(['notified_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('charges', fn (Blueprint $table) => $table->dropColumn('notified_at'));
    }
};
