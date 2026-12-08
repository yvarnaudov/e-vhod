<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ЗУЕС чл. 17, ал. 7: some decisions also need more than half of the number of objects.
        Schema::table('agenda_items', function (Blueprint $table) {
            $table->boolean('also_by_objects')->default(false)->after('decision_type');
        });

        // The quorum is "at least 51%" (it used to be "more than 50%"): what was stored as 50 becomes 51, so nothing is relaxed by the change of wording.
        DB::table('assemblies')->where('quorum_required_bp', 5000)->whereIn('status', ['draft', 'invited', 'held'])->update(['quorum_required_bp' => 5100]);

        foreach (DB::table('tenants')->whereNotNull('settings')->get(['id', 'settings']) as $tenant) {
            $settings = json_decode($tenant->settings, true);
            if (! is_array($settings) || ! isset($settings['assembly'])) {
                continue;
            }

            if ((float) ($settings['assembly']['quorum_pct'] ?? 0) === 50.0) {
                $settings['assembly']['quorum_pct'] = 51;
            }
            unset($settings['assembly']['repeat_uses_present']); // no longer a setting: the rules of чл. 17 do not change in a repeat session

            DB::table('tenants')->where('id', $tenant->id)->update(['settings' => json_encode($settings)]);
        }
    }

    public function down(): void
    {
        Schema::table('agenda_items', function (Blueprint $table) {
            $table->dropColumn('also_by_objects');
        });
    }
};
