<?php

namespace App\Services\Portal;

use App\Enums\LedgerAccount;
use App\Enums\LedgerKind;
use App\Models\LedgerEntry;
use App\Models\ManualOperation;
use App\Models\Scopes\RegistryVisibilityScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Ръчните операции в портала (PROJECT.md, т. 8, 05.12.2026): клиентът вижда
 * основанието на операциите по 418 и 491 (наемателят) и по 408 (собственикът),
 * без сторнираните и без самите сторна. Само чете.
 */
final class PortalManualOperations
{
    /**
     * @param  'lease_contract_id'|'owner_contract_id'  $column
     * @param  list<LedgerAccount>  $accounts
     * @return list<array{date: CarbonImmutable, number: int, reason: string, account: string, contract_id: int, amount: string}> най-новите първи
     */
    public function rows(int $companyId, string $column, Collection $contractIds, array $accounts): array
    {
        if ($contractIds->isEmpty()) {
            return [];
        }
        $entries = LedgerEntry::query()->withoutGlobalScope(RegistryVisibilityScope::class)
            ->where('company_id', $companyId)->whereIn($column, $contractIds)
            ->whereIn('account', array_map(fn (LedgerAccount $a) => $a->value, $accounts))
            ->where('kind', LedgerKind::ManualOperation->value)->orderBy('id')->get();
        $operations = ManualOperation::query()->withoutGlobalScopes()->where('company_id', $companyId)
            ->whereIn('id', $entries->pluck('manual_operation_id')->unique())
            ->whereNull('reversal_of_id')->whereDoesntHave('reversal')->get()->keyBy('id');

        $rows = [];
        foreach ($entries as $entry) {
            $operation = $operations->get($entry->manual_operation_id);
            if ($operation === null) {
                continue;
            }
            $rows[] = ['date' => $operation->operated_on, 'number' => $operation->number, 'reason' => $operation->reason,
                'account' => $entry->account->value, 'contract_id' => (int) $entry->{$column}, 'amount' => (string) $entry->amount];
        }
        usort($rows, fn ($a, $b) => [$b['date']->timestamp, $b['number']] <=> [$a['date']->timestamp, $a['number']]);

        return $rows;
    }
}
