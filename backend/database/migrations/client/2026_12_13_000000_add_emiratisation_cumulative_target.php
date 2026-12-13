<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('emiratisation_rules', function (Blueprint $table): void {
            // Annual growth is distinct from the cumulative year-end compliance target.
            $table->decimal('cumulative_target_percent', 5, 2)->nullable();
        });
        $ruleSetIds = DB::table('legal_rule_sets')->where('country_code', 'AE')
            ->where('jurisdiction', 'UAE_PRIVATE_SECTOR')->where('version', '2026.1')->pluck('id');
        DB::table('emiratisation_rules')->whereIn('legal_rule_set_id', $ruleSetIds)
            ->where('category', 'large_50_plus')->whereDate('effective_from', '2026-01-01')
            ->update(['cumulative_target_percent' => 10]);
        DB::table('emiratisation_rules')->whereIn('legal_rule_set_id', $ruleSetIds)
            ->where('category', 'large_50_plus')->whereDate('effective_from', '2026-01-01')
            ->where('contribution_frequency', 'annual')->where('contribution_amount_per_missing_citizen', 96000)
            ->update(['contribution_amount_per_missing_citizen' => 120000]);
        foreach (DB::table('legal_rule_items')->whereIn('legal_rule_set_id', $ruleSetIds)
            ->where('rule_key', 'emiratisation.contribution_amount_per_missing_citizen')->get() as $item) {
            if ((json_decode($item->value_json, true)['value'] ?? null) == 96000) {
                DB::table('legal_rule_items')->where('id', $item->id)
                    ->update(['value_json' => json_encode(['value' => 120000])]);
            }
        }
    }

    public function down(): void
    {
        // Keep corrected legal values when rolling back the schema.
        Schema::table('emiratisation_rules', fn (Blueprint $table) => $table->dropColumn('cumulative_target_percent'));
    }
};
