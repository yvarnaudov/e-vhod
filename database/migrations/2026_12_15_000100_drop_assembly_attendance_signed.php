<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The «signed» tick was only a note that someone had signed the paper attendance list: nothing counted or printed it.
        // The proof is the paper list itself (printed with an empty signature column); online participants are marked as such in the protocol.
        Schema::table('assembly_attendances', fn (Blueprint $table) => $table->dropColumn('signed'));
    }

    public function down(): void
    {
        Schema::table('assembly_attendances', fn (Blueprint $table) => $table->boolean('signed')->default(false)->after('proxy_document'));
    }
};
