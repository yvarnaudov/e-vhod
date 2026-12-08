<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who marked a unit present and how: the manager at the meeting (`in_person`) or the owner from the portal (`online`).
        Schema::table('assembly_attendances', function (Blueprint $table) {
            $table->foreignUuid('recorded_by')->nullable()->after('arrived_at')->constrained('users')->nullOnDelete();
            $table->string('recorded_via', 15)->default('in_person')->after('recorded_by');
        });
    }

    public function down(): void
    {
        Schema::table('assembly_attendances', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recorded_by');
            $table->dropColumn('recorded_via');
        });
    }
};
