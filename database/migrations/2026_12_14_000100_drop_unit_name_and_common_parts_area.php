<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Neither was shown or counted anywhere: a unit is named by its kind and number («Апартамент 4»), and nothing used the area of its common parts.
        Schema::table('units', fn (Blueprint $table) => $table->dropColumn(['name', 'common_parts_area']));
    }

    public function down(): void
    {
        Schema::table('units', function (Blueprint $table) {
            $table->string('name')->nullable()->after('floor');
            $table->decimal('common_parts_area', 10, 2)->nullable()->after('area');
        });
    }
};
