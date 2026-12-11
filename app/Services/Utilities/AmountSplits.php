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
use App\Models\Property;
use App\Models\Provider;
use App\Models\Scopes\CompanyScope;
use App\Models\Scopes\RegistryVisibilityScope;
use App\Models\UtilityAccount;
use App\Services\Charges\Cents;
use App\Services\Charges\Ledger;
use App\Support\Format;
use App\Support\Xlsx\XlsxReader;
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
 * - „Разпредели“ (стъпка 3): сума за всеки имот, сборът е точно сумата, която
 *   чака; Excel с „№ имот“ и „сума“ само попълва формата; „Отмени разбивката“
 *   е като „Преразпредели“ и със същите откази.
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
            ->whereIn('kind', [LedgerKind::UtilityPaid->value, LedgerKind::UtilitySplit->value, LedgerKind::UtilityCancel->value])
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
        return $this->usedBy($bill);
    }

    /**
     * Сметката вече е ползвана и дяловете ѝ не се връщат: дял в издадено известие,
     * неотменено решение или ръчна операция (съобщение), или null. Общо за
     * „Преразпредели“, „Отмени разбивката“ и „Отмени внесената сметка“.
     */
    public function usedBy(PaidUtilityBill $bill): ?string
    {
        $companyId = (int) $bill->company_id;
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
     * Разделените сметки на абонат „по суми“, които не са начислени изцяло: по
     * съотношение („Преразпредели по суми“) или със суми („Отмени разбивката“),
     * всяка с бутон или със съобщение защо не може.
     *
     * @return list<array{bill: PaidUtilityBill, kind: string, blocker: ?string}>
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
            $result[] = $this->isSplitByAmounts($bill)
                ? ['bill' => $bill, 'kind' => 'cancel', 'blocker' => $this->cancelBlocker($bill)]
                : ['bill' => $bill, 'kind' => 'resplit', 'blocker' => $this->blocker($bill)];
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
            Ledger::lockCompany($this->companyId());
            $blocker = $this->blocker($bill);
            if ($blocker !== null) {
                throw ValidationException::withMessages(['bill' => $blocker]);
            }

            $this->reverse($bill, 'resplit');
        });
    }

    /** Разпределена ли е сметката със сума за имот („Разпредели“), а не по съотношение. */
    public function isSplitByAmounts(PaidUtilityBill $bill): bool
    {
        return $this->entries((int) $bill->company_id)->where('paid_utility_bill_id', $bill->id)->whereNotNull('property_id')
            ->where('kind', LedgerKind::UtilitySplit->value)->where('amount', '>', 0)->exists();
    }

    /** Сумата, която чака разбивка (по 407 без имот), в центове. */
    public function awaitingCents(PaidUtilityBill $bill): int
    {
        return Cents::from((string) ($this->entries((int) $bill->company_id)->whereNull('property_id')
            ->where('paid_utility_bill_id', $bill->id)->sum('amount') ?: '0'));
    }

    /** @return Collection<int, Property> имотите на абоната на сметката, по реда им */
    public function properties(PaidUtilityBill $bill): Collection
    {
        $ids = DB::table('utility_account_properties')->where('company_id', $bill->company_id)
            ->where('utility_account_id', $bill->utility_account_id)->orderBy('position')->pluck('property_id')->map(fn ($id) => (int) $id);
        $properties = Property::query()->withoutGlobalScope(RegistryVisibilityScope::class)
            ->where('company_id', $bill->company_id)->whereIn('id', $ids)->get()->keyBy('id');

        return $ids->map(fn (int $id) => $properties->get($id))->filter()->values();
    }

    /** Защо сметката не може да се разпредели със суми (съобщение), или null. */
    public function splitBlocker(PaidUtilityBill $bill): ?string
    {
        if ((int) $bill->company_id !== $this->companyId()) {
            return __('utilities.split.not_found');
        }
        if (! $this->isAwaiting($bill)) {
            return __('utilities.split.not_waiting');
        }
        $account = UtilityAccount::query()->withoutGlobalScope(RegistryVisibilityScope::class)->find($bill->utility_account_id);
        if ($account?->split_method !== UtilitySplitMethod::Amounts) {
            return __('utilities.split.wrong_method');
        }

        return null;
    }

    /**
     * „Разпредели“: сума за всеки имот на абоната; сборът е точно сумата, която чака.
     * Записи „разбивка“ по 407: − без имот и + по всеки имот (нулевите не се пишат).
     *
     * @param  array<int|string, ?string>  $amounts  имот → сума („30,00“, „1 234.50“, празно = 0)
     */
    public function split(PaidUtilityBill $bill, array $amounts): void
    {
        $this->ensureCanManage();

        DB::transaction(function () use ($bill, $amounts) {
            $companyId = $this->companyId();
            Ledger::lockCompany($companyId);
            $blocker = $this->splitBlocker($bill);
            if ($blocker !== null) {
                throw ValidationException::withMessages(['bill' => $blocker]);
            }

            $order = $this->properties($bill)->pluck('id')->map(fn ($id) => (int) $id)->flip();
            $errors = [];
            $shares = [];
            foreach ($amounts as $propertyId => $value) {
                if (! is_numeric($propertyId) || ! $order->has((int) $propertyId)) {
                    $errors['amounts'] = __('utilities.split.property');

                    continue;
                }
                $cents = self::cents(is_scalar($value) ? (string) $value : '');
                if ($cents === null) {
                    $errors["amounts.{$propertyId}"] = __('utilities.split.amount');
                } elseif ($cents > 0) {
                    $shares[(int) $propertyId] = $cents;
                }
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $total = $this->awaitingCents($bill);
            $sum = array_sum($shares);
            if ($sum !== $total) {
                throw ValidationException::withMessages(['total' => __('utilities.split.total', [
                    'sum' => Format::money(Cents::format($sum)), 'total' => Format::money(Cents::format($total)),
                    'diff' => Format::money(Cents::format(abs($total - $sum))),
                ])]);
            }

            $month = $bill->paid_at->startOfMonth()->startOfDay();
            $attributes = ['account' => LedgerAccount::Utility, 'type' => ChargeType::Utility, 'paid_utility_bill_id' => $bill->id];
            Ledger::book($month, LedgerKind::UtilitySplit, $attributes, -$total);
            uksort($shares, fn (int $x, int $y) => $order[$x] <=> $order[$y]);
            foreach ($shares as $propertyId => $cents) {
                Ledger::book($month, LedgerKind::UtilitySplit, $attributes + ['property_id' => $propertyId], $cents);
            }

            $this->audit($bill, 'split', ['amount' => ['old' => null, 'new' => Cents::format($total)],
                'shares' => ['old' => null, 'new' => array_map(fn (int $cents) => Cents::format($cents), $shares)]]);
        });
    }

    /** „Отмени разбивката“: обратни записи; сметката отново чака разбивка. */
    public function cancelSplit(PaidUtilityBill $bill): void
    {
        $this->ensureCanManage();

        DB::transaction(function () use ($bill) {
            Ledger::lockCompany($this->companyId());
            $blocker = $this->cancelBlocker($bill);
            if ($blocker !== null) {
                throw ValidationException::withMessages(['bill' => $blocker]);
            }

            $this->reverse($bill, 'cancel_split');
        });
    }

    /** Защо разбивката не може да се отмени (съобщение), или null. */
    public function cancelBlocker(PaidUtilityBill $bill): ?string
    {
        if ((int) $bill->company_id !== $this->companyId()) {
            return __('utilities.resplit.not_found');
        }
        if ($this->isAwaiting($bill)) {
            return __('utilities.resplit.waiting');
        }
        if (! $this->isSplitByAmounts($bill)) {
            return __('utilities.split.not_split');
        }

        return $this->blocker($bill);
    }

    /**
     * Excel с колони „№ имот“ (номерът в приложението) и „сума“: само попълва
     * формата. Нищо не се записва.
     *
     * @return array{amounts: array<int, string>, notes: list<string>}
     */
    public function fromExcel(PaidUtilityBill $bill, string $path): array
    {
        $rows = (new XlsxReader)->rows($path) ?? throw ValidationException::withMessages(['file' => __('utilities.split.excel.not_xlsx')]);
        $byNumber = $this->properties($bill)->keyBy(fn (Property $p) => (string) $p->number);

        foreach (array_slice($rows, 0, 20, true) as $headerIndex => $header) {
            $names = array_map(fn ($name) => mb_strtolower(Provider::normalizeName((string) $name) ?? ''), $header);
            $numberColumn = array_search('№ имот', $names, true);
            $amountColumn = array_search('сума', $names, true);
            if ($numberColumn === false || $amountColumn === false) {
                continue;
            }

            $amounts = $notes = [];
            foreach (array_slice($rows, $headerIndex + 1, null, true) as $index => $cells) {
                $number = trim((string) ($cells[$numberColumn] ?? ''));
                $value = trim((string) ($cells[$amountColumn] ?? ''));
                if ($number === '' && $value === '') {
                    continue;
                }
                $line = $index + 1;
                $number = preg_match('/^(\d+)\.0+$/', $number, $match) ? $match[1] : $number;
                $property = $byNumber->get($number);
                $cents = self::cents($value, true);
                if ($property === null) {
                    $notes[] = __('utilities.split.excel.unknown', ['line' => $line, 'number' => $number]);
                } elseif ($cents === null) {
                    $notes[] = __('utilities.split.excel.amount', ['line' => $line, 'value' => $value]);
                } elseif (array_key_exists($property->id, $amounts)) {
                    $notes[] = __('utilities.split.excel.repeated', ['line' => $line, 'number' => $number]);
                } else {
                    $amounts[$property->id] = Cents::format($cents);
                }
            }

            return ['amounts' => $amounts, 'notes' => $notes];
        }

        throw ValidationException::withMessages(['file' => __('utilities.split.excel.columns')]);
    }

    /**
     * Сума в центове, 0 или повече, до два знака: „30“, „30,5“, „1 234,56“, „70.00“;
     * празно е 0. От Excel: число като „70.000000001“ се закръгля до цент. null при грешка.
     */
    private static function cents(string $value, bool $fromExcel = false): ?int
    {
        $value = str_replace([' ', "\u{00A0}", '€'], '', trim($value));
        if ($value === '') {
            return 0;
        }
        if (preg_match('/^\d+([.,]\d{1,2})?$/', $value)) {
            return Cents::from(str_replace(',', '.', $value));
        }
        if ($fromExcel && is_numeric($value) && (float) $value >= 0) {
            $cents = (float) $value * 100;

            return abs($cents - round($cents)) < 0.0001 ? (int) round($cents) : null;
        }

        return null;
    }

    private function ensureCanManage(): void
    {
        if (! WorksheetRules::canManage(Auth::user())) {
            throw new AuthorizationException(__('utilities.split.forbidden'));
        }
    }

    /** Обратните записи на дяловете на сметката: − по всеки имот и + без имот. Проверките са направени. */
    private function reverse(PaidUtilityBill $bill, string $event): void
    {
        $companyId = $this->companyId();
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

        $this->audit($bill, $event, ['amount' => ['old' => null, 'new' => Cents::format($total)], 'dropped_rows' => ['old' => null, 'new' => $dropped]]);
    }

    private function audit(PaidUtilityBill $bill, string $event, array $changes): void
    {
        AuditLog::query()->make()->forceFill([
            'company_id' => $this->companyId(), 'user_id' => Auth::id(),
            'auditable_type' => $bill->getTable(), 'auditable_id' => $bill->id, 'event' => $event, 'changes' => $changes,
        ])->save();
    }
}
