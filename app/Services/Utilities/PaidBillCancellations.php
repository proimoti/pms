<?php

namespace App\Services\Utilities;

use App\Enums\ChargeType;
use App\Enums\LedgerAccount;
use App\Enums\LedgerKind;
use App\Models\AuditLog;
use App\Models\ChargeDraft;
use App\Models\PaidUtilityBill;
use App\Models\PaidUtilityBillCancellation;
use App\Models\Scopes\CompanyScope;
use App\Services\Charges\Cents;
use App\Services\Charges\Ledger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * „Отмени внесената сметка“ (решено 10.12.2026, PROJECT.md, т. 5.3): за сметка,
 * внесена с грешка, за да се внесе отново.
 *
 * - само администраторът на фирмата, с причина (до 500 знака);
 * - отказ, ако дял е в издадено известие, ако има разбивка по суми, решение
 *   или ръчна операция по сметката;
 * - експортирана сметка се отменя с предупреждение: обратните записи излизат
 *   в следващия пакет като сторно;
 * - обратни записи „отменена сметка“ за всеки остатък на сметката по 407 (по
 *   имот, без имот или по фонда), в месеца на плащане; нищо не се трие;
 *   редовете ѝ в неиздадена работна таблица отпадат;
 * - отмяната е отделен запис (причина, кой, кога); номерът на превода се
 *   освобождава за нов внос (UtilityImporter).
 */
final class PaidBillCancellations
{
    public function __construct(private readonly AmountSplits $splits) {}

    private function companyId(): int
    {
        return CompanyScope::restrictedCompanyId() ?? throw new LogicException('Отмяната иска влязъл служител на фирма.');
    }

    /** Защо сметката не може да се отмени (съобщение), или null. */
    public function blocker(PaidUtilityBill $bill): ?string
    {
        if ((int) $bill->company_id !== $this->companyId()) {
            return __('utilities.cancel_bill.not_found');
        }
        if (DB::table('paid_utility_bill_cancellations')->where('paid_utility_bill_id', $bill->id)->exists()) {
            return __('utilities.cancel_bill.already');
        }
        if ($this->splits->isSplitByAmounts($bill) && ! $this->splits->isAwaiting($bill)) {
            return __('utilities.cancel_bill.split');
        }

        return $this->splits->usedBy($bill);
    }

    /** Запис от сметката вече е в пакет за експорта. */
    public function isExported(PaidUtilityBill $bill): bool
    {
        return DB::table('export_batch_entries as x')->join('ledger_entries as e', 'e.id', '=', 'x.ledger_entry_id')
            ->where('e.company_id', $bill->company_id)->where('e.paid_utility_bill_id', $bill->id)->exists();
    }

    public function cancel(PaidUtilityBill $bill, ?string $reason): void
    {
        if (! Auth::user()?->is_company_admin) {
            throw new AuthorizationException(__('utilities.cancel_bill.forbidden'));
        }
        $reason = trim((string) $reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => __('utilities.cancel_bill.reason_required')]);
        }

        DB::transaction(function () use ($bill, $reason) {
            $companyId = $this->companyId();
            Ledger::lockCompany($companyId);
            $blocker = $this->blocker($bill);
            if ($blocker !== null) {
                throw ValidationException::withMessages(['bill' => $blocker]);
            }
            $exported = $this->isExported($bill);

            // Всеки остатък на сметката по 407: по имот, без имот (по суми) или по фонда.
            $month = $bill->paid_at->startOfMonth()->startOfDay();
            $groups = DB::table('ledger_entries')->where('company_id', $companyId)->where('paid_utility_bill_id', $bill->id)
                ->where('account', LedgerAccount::Utility->value)
                ->groupBy('property_id', 'fund_id')->selectRaw('property_id, fund_id, SUM(amount) as amount, MIN(id) as first_id')
                ->orderBy('first_id')->get();
            $total = 0;
            foreach ($groups as $group) {
                $cents = Cents::from((string) $group->amount);
                Ledger::book($month, LedgerKind::UtilityCancel, [
                    'account' => LedgerAccount::Utility, 'type' => ChargeType::Utility, 'paid_utility_bill_id' => $bill->id,
                    'property_id' => $group->property_id, 'fund_id' => $group->fund_id, 'reason' => $reason,
                ], -$cents);
                $total += $cents;
            }

            // Редовете ѝ в неиздадена работна таблица отпадат (дял в издадено известие вече е отказ).
            $dropped = ChargeDraft::query()->withoutGlobalScopes()->where('company_id', $companyId)->where('paid_utility_bill_id', $bill->id)->delete();

            PaidUtilityBillCancellation::query()->create([
                'paid_utility_bill_id' => $bill->id, 'reason' => $reason, 'was_exported' => $exported, 'cancelled_by' => Auth::id(),
            ]);

            AuditLog::query()->make()->forceFill([
                'company_id' => $companyId, 'user_id' => Auth::id(),
                'auditable_type' => $bill->getTable(), 'auditable_id' => $bill->id, 'event' => 'cancel_bill',
                'changes' => ['reason' => ['old' => null, 'new' => $reason], 'amount' => ['old' => Cents::format($total), 'new' => '0.00'],
                    'exported' => ['old' => null, 'new' => $exported], 'dropped_rows' => ['old' => null, 'new' => $dropped]],
            ])->save();
        });
    }
}
