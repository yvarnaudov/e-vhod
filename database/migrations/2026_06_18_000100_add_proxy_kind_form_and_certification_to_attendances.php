<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ЗУЕС чл. 14: who may represent (an adult household member entered in the book, another owner, the representative of a legal person
        // or — with a notarized signature or a lawyer — anyone else), in which form (orally in the meeting, in writing, as an e-mailed
        // electronic document) and how a written authorization by a third person was certified.
        Schema::table('assembly_attendances', function (Blueprint $table) {
            $table->string('proxy_kind', 20)->nullable()->after('proxy_name');
            $table->string('proxy_form', 12)->nullable()->after('proxy_kind');
            $table->string('proxy_certification', 10)->nullable()->after('proxy_form');
        });
    }

    public function down(): void
    {
        Schema::table('assembly_attendances', fn (Blueprint $table) => $table->dropColumn(['proxy_kind', 'proxy_form', 'proxy_certification']));
    }
};
