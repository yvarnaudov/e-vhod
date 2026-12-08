<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        // A survey of the owners of one building: non-binding, unlike a vote in the general assembly.
        Schema::create('surveys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->boolean('anonymous')->default(false);          // true: nobody can tell who answered what
            $table->string('show_results')->default('after_close'); // what the owners may see: never | after_close | always
            $table->string('status')->default('draft');              // draft | open | closed
            $table->dateTime('closes_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'building_id', 'status']);
        });

        Schema::create('survey_questions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('survey_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('text', 500);
            $table->string('type');                                 // single | multiple | text
            $table->boolean('required')->default(true);
            $table->json('options')->nullable();                    // [{id, label}] for single and multiple
            $table->timestamps();

            $table->index(['survey_id', 'position']);
        });

        // Who has answered, for which unit: one per unit and survey. Kept apart from the answers, so an anonymous survey stores no link between them.
        Schema::create('survey_participations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('survey_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('unit_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('submitted_at');

            $table->unique(['survey_id', 'unit_id']);
        });

        // What was answered: {question id: option id | [option ids] | text}. `unit_id` is null for an anonymous survey, and there are no timestamps on purpose.
        Schema::create('survey_answers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('survey_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('unit_id')->nullable()->constrained()->cascadeOnDelete();
            $table->json('answers');

            $table->index('survey_id');
        });

        // New permissions: the roles that exist get them (the administrator has every permission by definition).
        $now = now();
        $grant = ['admin' => ['surveys.view', 'surveys.manage'], 'manager' => ['surveys.view', 'surveys.manage'], 'cashier' => ['surveys.view'], 'board' => ['surveys.view']];
        foreach (DB::table('roles')->whereIn('key', array_keys($grant))->get(['id', 'key']) as $role) {
            foreach ($grant[$role->key] as $permission) {
                DB::table('role_permissions')->insertOrIgnore([
                    'id' => (string) Str::uuid(), 'role_id' => $role->id, 'permission' => $permission, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_permissions')->whereIn('permission', ['surveys.view', 'surveys.manage'])->delete();
        Schema::dropIfExists('survey_answers');
        Schema::dropIfExists('survey_participations');
        Schema::dropIfExists('survey_questions');
        Schema::dropIfExists('surveys');
    }
};
