<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('signals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('unit_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('reporter_person_id')->nullable()->constrained('persons')->nullOnDelete(); // who reported it (entered by staff on their behalf)
            $table->foreignUuid('reported_by_user_id')->nullable()->constrained('users')->nullOnDelete(); // who typed it in / portal user
            $table->string('category', 25);
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('location')->nullable(); // "вход Б, 3-и етаж"
            $table->string('priority', 10)->default('normal');
            $table->string('status', 15)->default('new');
            $table->foreignUuid('assigned_to_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'building_id', 'status']);
        });

        Schema::create('signal_comments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('signal_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->boolean('internal')->default(false); // internal notes are never shown to residents
            $table->timestamps();

            $table->index(['signal_id', 'created_at']);
        });

        // Overdue reminders: remember which charges were already mentioned in a reminder e-mail.
        Schema::table('charges', function (Blueprint $table) {
            $table->timestamp('reminded_at')->nullable()->after('generated_at');
        });
    }

    public function down(): void
    {
        Schema::table('charges', fn (Blueprint $table) => $table->dropColumn('reminded_at'));
        Schema::dropIfExists('signal_comments');
        Schema::dropIfExists('signals');
    }
};
