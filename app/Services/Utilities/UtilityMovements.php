<?php

namespace App\Services\Utilities;

use App\Enums\LedgerAccount;
use App\Enums\LedgerKind;
use App\Models\LeaseContract;
use App\Models\LedgerEntry;
use App\Models\ManualOperation;
use App\Models\PaidUtilityBill;
use App\Models\PaidUtilityBillPart;
use App\Models\Property;
use App\Models\Scopes\CompanyScope;
use App\Models\Statement;
use App\Models\UtilityAccount;
use App\Models\UtilityAccountProperty;
use App\Models\UtilityDecision;
use App\Services\Charges\Cents;
use LogicException;

/**
 * „Движение по 407“ за абонат (решено 08.12.2026): за всеки имот на абоната
 * хронологично записите по 407 на имота (без фонда), които идват от сметките
 * на този абонат или от ръчна операция по него, с текущо салдо; решение
 * „към следващия наемател“ (неотменено) е бележка без сума. Само четене.
 *
 * Видове редове: paid, issue, correction, manager, manager_cancel, manual,
 * manual_reversal, next_tenant, other.
 */
final class UtilityMovements
{
    /** Салдото по 407 на абоната за един имот, в центове (0, ако имотът не е негов). Също в прегледа на ръчната операция. */
    public function balanceOf(UtilityAccount $account, int $propertyId): int
    {
        $item = collect($this->for($account)['properties'])->firstWhere('property_id', $propertyId);

        return $item === null ? 0 : Cents::from($item['balance']);
    }

    /** @return array{properties: list<array>, awaiting: string, total: string} */
    public function for(UtilityAccount $account): array
    {
        $companyId = CompanyScope::restrictedCompanyId() ?? throw new LogicException('Движението иска влязъл служител на фирма.');
        if ((int) $account->company_id !== $companyId) {
            return ['properties' => [], 'awaiting' => '0.00', 'total' => '0.00'];
        }

        $visible = Property::query()->pluck('id')->map(fn ($id) => (int) $id)->flip();
        $lines = UtilityAccountProperty::query()->withoutGlobalScopes()->with(['property' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('company_id', $companyId)->where('utility_account_id', $account->id)
            ->orderBy('position')->get()
            ->filter(fn ($line) => $visible->has((int) $line->property_id))->values();
        $propertyIds = $lines->pluck('property_id')->map(fn ($id) => (int) $id)->all();

        $bills = PaidUtilityBill::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)->where('utility_account_id', $account->id)->get()->keyBy('id');
        $parts = PaidUtilityBillPart::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)->whereIn('paid_utility_bill_id', $bills->keys())->get()
            ->groupBy('paid_utility_bill_id');

        $base = fn () => LedgerEntry::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)->where('account', LedgerAccount::Utility->value)
            ->whereNull('fund_id')->whereIn('property_id', $propertyIds);

        $entries = $base()->whereIn('paid_utility_bill_id', $bills->keys())->get();
        $entries = $entries->merge($this->manualEntries($base()->whereNull('paid_utility_bill_id')->whereNotNull('manual_operation_id')->get(), $account));

        $operations = ManualOperation::query()->withoutGlobalScopes()->where('company_id', $companyId)
            ->whereIn('id', $entries->pluck('manual_operation_id')->filter()->unique())->get()->keyBy('id');
        $statements = Statement::query()->withoutGlobalScopes()->with(['tenant' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('company_id', $companyId)->whereIn('id', $entries->pluck('statement_id')->filter()->unique())->get()->keyBy('id');

        // „Разбивка“ с минус след разпределяне със суми е отмяна, иначе е преразпределяне.
        $splitAt = $entries->filter(fn (LedgerEntry $e) => $e->kind === LedgerKind::UtilitySplit && Cents::from((string) $e->amount) > 0)
            ->groupBy(fn (LedgerEntry $e) => $e->paid_utility_bill_id.':'.$e->property_id)->map(fn ($group) => (int) $group->min('id'));

        $rows = [];
        foreach ($entries as $entry) {
            $row = $this->entryRow($entry, $bills, $parts, $operations, $statements);
            $first = $splitAt->get($entry->paid_utility_bill_id.':'.$entry->property_id);
            if ($row['kind'] === 'resplit' && $first !== null && $first < (int) $entry->id) {
                $row['kind'] = 'unsplit';
            }
            $rows[(int) $entry->property_id][] = $row;
        }
        foreach ($this->nextTenantNotes($companyId, $bills->keys()->all(), $propertyIds) as $note) {
            $rows[$note['property_id']][] = $note;
        }

        $properties = [];
        $total = 0;
        foreach ($lines as $line) {
            $propertyRows = $rows[(int) $line->property_id] ?? [];
            usort($propertyRows, fn (array $x, array $y) => [$x['date'], $x['order']] <=> [$y['date'], $y['order']]);
            $balance = 0;
            foreach ($propertyRows as &$row) {
                $balance += $row['amount'] === null ? 0 : Cents::from($row['amount']);
                $row['balance'] = Cents::format($balance);
                unset($row['order'], $row['property_id']);
            }
            unset($row);
            $total += $balance;
            $properties[] = ['property_id' => (int) $line->property_id, 'property' => $line->property, 'share' => $line->share,
                'balance' => Cents::format($balance), 'rows' => $propertyRows];
        }

        // Абонат „по суми“ (08.12.2026): сумата по 407 без имот чака разбивка; влиза в общото.
        $awaiting = Cents::from((string) (LedgerEntry::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)->where('account', LedgerAccount::Utility->value)
            ->whereNull('fund_id')->whereNull('property_id')->whereIn('paid_utility_bill_id', $bills->keys())
            ->sum('amount') ?: '0'));

        return ['properties' => $properties, 'awaiting' => Cents::format($awaiting), 'total' => Cents::format($total + $awaiting)];
    }

    /** Ръчните операции без сметка: само страната, която е по 407 на този абонат и този имот. */
    private function manualEntries($entries, UtilityAccount $account)
    {
        $operations = ManualOperation::query()->withoutGlobalScopes()->where('company_id', $account->company_id)
            ->whereIn('id', $entries->pluck('manual_operation_id')->unique())->get()->keyBy('id');

        return $entries->filter(function (LedgerEntry $entry) use ($operations, $account) {
            $operation = $operations->get($entry->manual_operation_id);
            if ($operation === null) {
                return false;
            }
            // 407 расте с дебита; сторното е с обратен знак.
            $direction = $operation->reversal_of_id === null ? 1 : -1;
            $side = Cents::from((string) $entry->amount) * $direction > 0 ? 'debit' : 'credit';

            return (int) $operation->{$side.'_utility_account_id'} === (int) $account->id
                && (int) $operation->{$side.'_property_id'} === (int) $entry->property_id;
        });
    }

    private function entryRow(LedgerEntry $entry, $bills, $parts, $operations, $statements): array
    {
        $amount = Cents::from((string) $entry->amount);
        $bill = $bills->get($entry->paid_utility_bill_id);
        $operation = $operations->get($entry->manual_operation_id);
        $statement = $statements->get($entry->statement_id);

        [$kind, $date] = match ($entry->kind) {
            LedgerKind::UtilityPaid => ['paid', $bill?->paid_at ?? $entry->entry_date],
            LedgerKind::Issue => ['issue', $entry->entry_date],
            LedgerKind::Correction => ['correction', $entry->entry_date],
            LedgerKind::ManagerCost => [$amount < 0 ? 'manager' : 'manager_cancel', $entry->entry_date],
            LedgerKind::UtilitySplit => [$amount > 0 ? 'split' : 'resplit', $entry->entry_date],
            LedgerKind::UtilityCancel => ['cancelled', $entry->entry_date],
            LedgerKind::ManualOperation => [$operation?->reversal_of_id === null ? 'manual' : 'manual_reversal', $operation?->operated_on ?? $entry->entry_date],
            default => ['other', $entry->entry_date],
        };

        $billParts = $bill === null ? collect() : $parts->get($bill->id, collect());
        $share = $kind === 'paid' && $billParts->count() > 1
            ? $billParts->firstWhere('property_id', $entry->property_id)?->share : null;
        $number = $operation === null ? null : ($operation->reversal_of_id === null ? $operation->number
            : ManualOperation::query()->withoutGlobalScopes()->whereKey($operation->reversal_of_id)->value('number'));

        return [
            'property_id' => (int) $entry->property_id, 'order' => (int) $entry->id,
            'date' => $date->toDateString(), 'kind' => $kind, 'amount' => Cents::format($amount),
            'bill_id' => $bill?->id, 'statement_id' => $statement?->id, 'manual_operation_id' => $operation?->id,
            'reference' => in_array($kind, ['paid', 'cancelled'], true) ? $bill?->reference : null,
            'share' => $share, 'bill_amount' => $share === null ? null : (string) $bill->amount,
            'statement_number' => $statement?->number, 'tenant' => $statement?->tenant?->name,
            'month' => $entry->month, 'operation_number' => $number,
            'reason' => $operation?->reversal_of_id !== null ? $operation->reversal_reason : $entry->reason, 'kind_label' => $kind === 'other' ? $entry->kindLabel('charges.issue.kinds') : null,
        ];
    }

    /** Неотменените решения „към следващия наемател“: бележка без сума. */
    private function nextTenantNotes(int $companyId, array $billIds, array $propertyIds): array
    {
        $decisions = UtilityDecision::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)->where('kind', UtilityDecision::NEXT_TENANT)->whereNull('cancelled_at')
            ->whereIn('paid_utility_bill_id', $billIds)->whereIn('property_id', $propertyIds)->get();
        $leases = LeaseContract::query()->withoutGlobalScopes()->where('company_id', $companyId)
            ->whereIn('id', $decisions->pluck('lease_contract_id'))->get()->keyBy('id');

        return $decisions->map(fn (UtilityDecision $decision) => [
            'property_id' => (int) $decision->property_id, 'order' => PHP_INT_MAX - 1_000_000 + (int) $decision->id,
            'date' => $decision->decided_at->toDateString(), 'kind' => 'next_tenant', 'amount' => null,
            'bill_id' => (int) $decision->paid_utility_bill_id, 'statement_id' => null, 'manual_operation_id' => null,
            'reference' => null, 'share' => null, 'bill_amount' => null, 'statement_number' => null, 'tenant' => null,
            'month' => null, 'operation_number' => null, 'reason' => $decision->reason, 'kind_label' => null,
            'lease_number' => $leases->get($decision->lease_contract_id)?->number, 'decided_amount' => (string) $decision->amount,
        ])->all();
    }
}
