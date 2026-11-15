<?php

namespace App\Services\Compliance;

use App\Models\LegalRuleSet;
use Illuminate\Validation\ValidationException;

class LegalRuleRepository
{
    public function activeRuleSet(?string $date = null): ?LegalRuleSet
    {
        $date ??= now()->toDateString();
        $sets = LegalRuleSet::query()
            ->where('country_code', 'AE')
            ->where('status', 'active')
            ->where('jurisdiction', 'UAE_PRIVATE_SECTOR')
            ->whereDate('effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date))
            ->with('items')
            ->orderByDesc('effective_from')
            ->get();
        if ($sets->count() > 1) {
            throw ValidationException::withMessages(['legal_rules' => ['Overlapping legal rule versions require configuration review.']]);
        }

        return $sets->first();
    }

    public function values(?string $date = null): array
    {
        $ruleSet = $this->activeRuleSet($date);

        if (! $ruleSet) {
            return [];
        }

        return $ruleSet->items
            ->mapWithKeys(fn ($item) => [$item->rule_key => $item->value_json['value'] ?? null])
            ->all();
    }
}
