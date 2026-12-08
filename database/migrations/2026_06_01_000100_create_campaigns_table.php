<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaigns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('building_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('fund_id')->constrained('funds')->restrictOnDelete();
            $table->foreignUuid('assembly_id')->nullable()->constrained('assemblies')->nullOnDelete(); // the decision behind it
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('calc_method', 30);               // split methods only: the target is a TOTAL
            $table->bigInteger('target_minor');
            $table->char('currency', 3)->default('EUR');
            $table->date('due_date');
            $table->string('status', 20)->default('draft');  // draft → active → closed | cancelled
            $table->timestamp('launched_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'building_id']);
        });

        Schema::table('charges', function (Blueprint $table) {
            $table->foreignUuid('campaign_id')->nullable()->after('fee_schedule_id')->constrained('campaigns')->nullOnDelete();
            $table->index('campaign_id');
        });
    }

    public function down(): void
    {
        Schema::table('charges', function (Blueprint $table) {
            $table->dropConstrainedForeignId('campaign_id');
        });
        Schema::dropIfExists('campaigns');
    }
};
