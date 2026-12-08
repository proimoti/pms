<?php

namespace App\Services\Utilities;

use App\Enums\ChargeType;
use App\Enums\LedgerAccount;
use App\Enums\LedgerKind;
use App\Enums\UtilitySplitMethod;
use App\Models\AuditLog;
use App\Models\ChargeDraft;
use App\Models\Concerns\WorksheetRules;
use App\Models\PaidUtilityBill;
use App\Models\Scopes\CompanyScope;
use App\Models\Scopes\RegistryVisibilityScope;
use App\Models\UtilityAccount;
use App\Services\Charges\Cents;
use App\Services\Charges\Ledger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Общ абонат „по суми“ (решено 08.12.2026). Състоянието е в книгата (сметката
 * и частите ѝ са само за добавяне):
 *
 * - „чака разбивка“: по 407 на сметката има салдо без имот (вносът на абонат
 *   „по суми“ записва цялата сума без имот);
 * - сумата по имот за месеца: платената част плюс записите „разбивка“;
 * - „Преразпредели по суми“ за сметка, разделена по съотношение преди смяната
 *   на абоната: „разбивка“ − по всеки имот и + без имот, в месеца на плащане;
 *   старите части остават като история; редовете ѝ в неиздадена работна
 *   таблица отпадат. Не може, ако дял е в издадено известие (поправката е с
 *   ръчна корекция), ако има решение или ръчна операция по сметката.
 * - решава само служител с „четене и запис“ и „всички имоти“.
 */
final class AmountSplits
{
    private function companyId(): int
    {
        return CompanyScope::restrictedCompanyId() ?? throw new LogicException('Разбивката иска влязъл служител на фирма.');
    }

    /** Записите по 407 на сметки (без фонда). */
    private function entries(int $companyId)
    {
        return DB::table('ledger_entries')->where('company_id', $companyId)
            ->where('account', LedgerAccount::Utility->value)->whereNull('fund_id')->whereNotNull('paid_utility_bill_id');
    }

    /** @return Collection<int, PaidUtilityBill> сметките, които чакат разбивка, най-старите първи */
    public function awaiting(): Collection
    {
        $companyId = $this->companyId();
        $ids = $this->entries($companyId)->whereNull('property_id')
            ->groupBy('paid_utility_bill_id')->havingRaw('SUM(amount) <> 0')->pluck('paid_utility_bill_id');

        return PaidUtilityBill::query()->withoutGlobalScope(RegistryVisibilityScope::class)
            ->where('company_id', $companyId)->whereIn('id', $ids)
            ->with(['account' => fn ($q) => $q->withoutGlobalScope(RegistryVisibilityScope::class)->with('provider')])
            ->orderBy('paid_at')->orderBy('id')->get();
    }

    /**
     * Редовете на „Чакат разбивка“: всяка сума по 407 без имот и без фонд, независимо
     * от начина на абоната. Ако абонатът не е „по суми“, редът е грешка (09.12.2026):
     * показва се в червено и без „Разпредели“.
     *
     * @return list<array{bill: PaidUtilityBill, amount: string, wrong: bool}>
     */
    public function awaitingRows(): array
    {
        $bills = $this->awaiting();
        $sums = $this->entries($this->companyId())->whereNull('property_id')->whereIn('paid_utility_bill_id', $bills->pluck('id'))
            ->groupBy('paid_utility_bill_id')->selectRaw('paid_utility_bill_id, SUM(amount) as amount')->pluck('amount', 'paid_utility_bill_id');

        return $bills->map(fn (PaidUtilityBill $bill) => [
            'bill' => $bill,
            'amount' => Cents::format(Cents::from((string) $sums[$bill->id])),
            'wrong' => $bill->account?->split_method !== UtilitySplitMethod::Amounts,
        ])->values()->all();
    }

    public function isAwaiting(PaidUtilityBill $bill): bool
    {
        return Cents::from((string) ($this->entries((int) $bill->company_id)->whereNull('property_id')
            ->where('paid_utility_bill_id', $bill->id)->sum('amount') ?: '0')) !== 0;
    }

    public function hasAwaiting(UtilityAccount $account): bool
    {
        return $this->entries((int) $account->company_id)->whereNull('property_id')
            ->whereIn('paid_utility_bill_id', DB::table('paid_utility_bills')->where('company_id', $account->company_id)
                ->where('utility_account_id', $account->id)->select('id'))
            ->groupBy('paid_utility_bill_id')->havingRaw('SUM(amount) <> 0')->exists();
    }

    /** @return array<int, int> имот → сума на сметката по имота в центове (платено и разбивка), без нулевите */
    private function shares(PaidUtilityBill $bill): array
    {
        return $this->entries((int) $bill->company_id)->where('paid_utility_bill_id', $bill->id)->whereNotNull('property_id')
            ->whereIn('kind', [LedgerKind::UtilityPaid->value, LedgerKind::UtilitySplit->value])
            ->groupBy('property_id')->selectRaw('property_id, SUM(amount) as amount')->get()
            ->mapWithKeys(fn ($row) => [(int) $row->property_id => Cents::from((string) $row->amount)])
            ->filter(fn (int $cents) => $cents !== 0)->all();
    }

    /** Защо сметката не може да се преразпредели по суми (съобщение), или null. */
    public function blocker(PaidUtilityBill $bill): ?string
    {
        $companyId = $this->companyId();
        if ((int) $bill->company_id !== $companyId) {
            return __('utilities.resplit.not_found');
        }
        $account = UtilityAccount::query()->withoutGlobalScope(RegistryVisibilityScope::class)->find($bill->utility_account_id);
        if ($account === null || $account->split_method !== UtilitySplitMethod::Amounts) {
            return __('utilities.resplit.not_amounts');
        }
        if ($this->isAwaiting($bill)) {
            return __('utilities.resplit.waiting');
        }
        if ($this->shares($bill) === []) {
            return __('utilities.resplit.no_shares');
        }
        $statements = DB::table('statement_lines as l')->join('statements as s', 's.id', '=', 'l.statement_id')
            ->where('l.company_id', $companyId)->where('l.paid_utility_bill_id', $bill->id)
            ->orderBy('s.number')->distinct()->pluck('s.number');
        if ($statements->isNotEmpty()) {
            return __('utilities.resplit.issued', ['numbers' => $statements->implode(', ')]);
        }
        if (DB::table('utility_decisions')->where('company_id', $companyId)->where('paid_utility_bill_id', $bill->id)->whereNull('cancelled_at')->exists()) {
            return __('utilities.resplit.decision');
        }
        $manual = $this->entries($companyId)->where('paid_utility_bill_id', $bill->id)->where('kind', LedgerKind::ManualOperation->value)->sum('amount');
        if (Cents::from((string) ($manual ?: '0')) !== 0) {
            return __('utilities.resplit.manual');
        }

        return null;
    }

    /**
     * Сметките на абонат „по суми“, които още са разделени по съотношение и не са
     * начислени изцяло: всяка с бутон или със съобщение защо не може.
     *
     * @return list<array{bill: PaidUtilityBill, blocker: ?string}>
     */
    public function candidates(UtilityAccount $account): array
    {
        if ($account->split_method !== UtilitySplitMethod::Amounts || (int) $account->company_id !== $this->companyId()) {
            return [];
        }

        $bills = PaidUtilityBill::query()->withoutGlobalScope(RegistryVisibilityScope::class)
            ->where('company_id', $account->company_id)->where('utility_account_id', $account->id)
            ->orderBy('paid_at')->orderBy('id')->get();

        $result = [];
        foreach ($bills as $bill) {
            if ($this->isAwaiting($bill) || $this->shares($bill) === []) {
                continue;
            }
            $left = $this->entries((int) $bill->company_id)->where('paid_utility_bill_id', $bill->id)->whereNotNull('property_id')->sum('amount');
            $issued = DB::table('statement_lines')->where('company_id', $bill->company_id)->where('paid_utility_bill_id', $bill->id)->exists();
            if ($issued && Cents::from((string) ($left ?: '0')) === 0) {
                continue; // начислена изцяло: няма какво да се преразпределя
            }
            $result[] = ['bill' => $bill, 'blocker' => $this->blocker($bill)];
        }

        return $result;
    }

    /** „Преразпредели по суми“: обратни записи на дяловете; сметката чака разбивка. */
    public function resplit(PaidUtilityBill $bill): void
    {
        if (! WorksheetRules::canManage(Auth::user())) {
            throw new AuthorizationException(__('utilities.resplit.forbidden'));
        }

        DB::transaction(function () use ($bill) {
            $companyId = $this->companyId();
            Ledger::lockCompany($companyId);
            $blocker = $this->blocker($bill);
            if ($blocker !== null) {
                throw ValidationException::withMessages(['bill' => $blocker]);
            }

            $month = $bill->paid_at->startOfMonth()->startOfDay();
            $total = 0;
            foreach (array_keys($this->shares($bill)) as $propertyId) {
                // Целият остатък по имота (решенията и ръчните операции вече са проверени: няма такива).
                $left = Cents::from((string) ($this->entries($companyId)->where('paid_utility_bill_id', $bill->id)
                    ->where('property_id', $propertyId)->sum('amount') ?: '0'));
                Ledger::book($month, LedgerKind::UtilitySplit, [
                    'account' => LedgerAccount::Utility, 'type' => ChargeType::Utility, 'property_id' => $propertyId, 'paid_utility_bill_id' => $bill->id,
                ], -$left);
                $total += $left;
            }
            Ledger::book($month, LedgerKind::UtilitySplit, [
                'account' => LedgerAccount::Utility, 'type' => ChargeType::Utility, 'paid_utility_bill_id' => $bill->id,
            ], $total);

            // Редовете ѝ в неиздадена работна таблица отпадат (дял в издадено известие вече е отказ).
            $dropped = ChargeDraft::query()->withoutGlobalScopes()->where('company_id', $companyId)->where('paid_utility_bill_id', $bill->id)->delete();

            AuditLog::query()->make()->forceFill([
                'company_id' => $companyId, 'user_id' => Auth::id(),
                'auditable_type' => $bill->getTable(), 'auditable_id' => $bill->id, 'event' => 'resplit',
                'changes' => ['amount' => ['old' => null, 'new' => Cents::format($total)], 'dropped_rows' => ['old' => null, 'new' => $dropped]],
            ])->save();
        });
    }
}
