<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assemblies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('parent_assembly_id')->nullable()->constrained('assemblies')->nullOnDelete();
            $table->string('type', 20); // regular | extraordinary
            $table->string('status', 15)->default('draft'); // draft | invited | held | closed | cancelled
            $table->dateTime('scheduled_at');
            $table->string('location');
            $table->foreignUuid('called_by_person_id')->nullable()->constrained('persons')->nullOnDelete();
            $table->date('invitation_posted_at')->nullable();
            $table->timestamp('invitation_sent_at')->nullable();
            $table->text('agenda_notes')->nullable();
            // Rules in force when the assembly was created (so later setting changes never rewrite history).
            $table->unsignedInteger('quorum_required_bp')->default(5000); // basis points: 5000 = 50.00%; 0 = no quorum needed (repeat session)
            $table->unsignedInteger('majority_bp')->default(5000);
            $table->unsignedSmallInteger('notice_days')->default(7);
            $table->decimal('quorum_reached_pct', 7, 4)->nullable();
            $table->boolean('quorum_reached')->nullable();
            $table->timestamp('held_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'building_id', 'scheduled_at']);
        });

        Schema::create('agenda_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('assembly_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('decision_type', 25); // majority_of_all | two_thirds_of_all | unanimous | majority_of_present | informational
            $table->text('proposal_text')->nullable();
            $table->foreignUuid('related_fee_schedule_id')->nullable()->constrained('fee_schedules')->nullOnDelete();
            // Frozen when the assembly is closed:
            $table->string('result', 15)->nullable(); // adopted | rejected | no_decision
            $table->decimal('for_pct', 7, 4)->nullable();
            $table->decimal('against_pct', 7, 4)->nullable();
            $table->decimal('abstain_pct', 7, 4)->nullable();
            $table->timestamps();

            $table->index(['assembly_id', 'position']);
        });

        Schema::create('assembly_attendances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('assembly_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('unit_id')->constrained()->cascadeOnDelete();
            $table->decimal('ideal_parts_snapshot', 12, 6);
            $table->foreignUuid('attendee_person_id')->nullable()->constrained('persons')->nullOnDelete();
            $table->string('proxy_name')->nullable();       // present through a proxy (пълномощник)
            $table->string('proxy_document')->nullable();   // reference of the power of attorney
            $table->boolean('signed')->default(false);
            $table->timestamp('arrived_at')->nullable();
            $table->timestamps();

            $table->unique(['assembly_id', 'unit_id']); // one voice per unit, however many co-owners
        });

        Schema::create('votes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('agenda_item_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('unit_id')->constrained()->cascadeOnDelete();
            $table->string('choice', 10); // for | against | abstain
            $table->decimal('ideal_parts_snapshot', 12, 6);
            $table->foreignUuid('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('recorded_via', 15)->default('in_person');
            $table->timestamps();

            $table->unique(['agenda_item_id', 'unit_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('votes');
        Schema::dropIfExists('assembly_attendances');
        Schema::dropIfExists('agenda_items');
        Schema::dropIfExists('assemblies');
    }
};
