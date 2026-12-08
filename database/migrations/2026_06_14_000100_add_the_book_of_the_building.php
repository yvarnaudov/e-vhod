<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ЗУЕС чл. 7, ал. 2–3 and 6: what the book of the етажна собственост holds beyond the owners and residents.
        Schema::table('persons', function (Blueprint $table) {
            $table->string('address')->nullable()->after('email'); // «адрес в страната» for invitations to someone who is away (чл. 13, ал. 2)
        });

        Schema::table('units', function (Blueprint $table) {
            $table->date('declaration_filed_on')->nullable()->after('fee_multiplier_note'); // the declaration of чл. 7, ал. 3 was handed in
        });

        // The time in which the owner/user and the household do not use the unit (чл. 7, ал. 2, т. 5).
        Schema::create('unit_absences', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('unit_id')->constrained()->cascadeOnDelete();
            $table->date('from_on');
            $table->date('to_on')->nullable();
            $table->string('note')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'unit_id']);
        });

        // Animals that are kept in a unit and taken out in public (чл. 7, ал. 6); a dog also has the number of its vet passport.
        Schema::create('animals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('unit_id')->constrained()->cascadeOnDelete();
            $table->string('species', 20); // dog | cat | other
            $table->string('name')->nullable();
            $table->string('vet_passport_number', 50)->nullable();
            $table->boolean('taken_out')->default(true); // only animals that are taken out count as a person in the fees (чл. 51, ал. 7)
            $table->date('registered_on')->nullable();
            $table->date('removed_on')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'unit_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('animals');
        Schema::dropIfExists('unit_absences');
        Schema::table('units', fn (Blueprint $table) => $table->dropColumn('declaration_filed_on'));
        Schema::table('persons', fn (Blueprint $table) => $table->dropColumn('address'));
    }
};
