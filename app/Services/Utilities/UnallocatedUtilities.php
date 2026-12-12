<?php

namespace App\Services\Utilities;

use App\Enums\LedgerAccount;
use App\Enums\LedgerKind;
use App\Models\ChargeDraft;
use App\Models\ChargeMonth;
use App\Models\LedgerEntry;
use App\Models\PaidUtilityBill;
use App\Models\PeriodLock;
use App\Models\Property;
use App\Models\Scopes\CompanyScope;
use App\Models\Scopes\RegistryVisibilityScope;
use App\Models\StatementLine;
use App\Models\UtilityDecision;
use App\Services\Charges\Cents;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * „Неразпределени битови сметки“ (PROJECT.md, т. 3.4 и част 5, решено
 * 23.11.2026): всяка платена сметка за имот, за която 407 на имота не е 0.
 * Само смята: не записва нищо.
 *
 * Основен списък (искат решение):
 * - празен имот през целия период; напуснал наемател след срока (предложено
 *   „за сметка на управителя“) — сметката още не е начислена никому;
 * - ръчно намален или махнат ред, частично начислена — в издаден месец;
 * - частта на другите наематели, когато „Издай сега“ е бил преди
 *   генерирането, а месецът е прескочен (генериран е по-късен месец).
 *
 * „Чакат месеца“ (без бутони): месецът ѝ още не е генериран, или е в работната
 * таблица на неиздаден месец, или е решена „към следващия наемател“ и чака
 * издаването. Сметките от фонд не са тук (те са на фонда, не на имота).
 *
 * Бързина (12.12.2026): данните за всички редове се четат наведнъж (няколко
 * заявки общо), а не с по няколко заявки за всеки ред; правилата са същите.
 */
final class UnallocatedUtilities
{
    /** Прочетеното наведнъж за текущото смятане (само в рамките на едно извикване). */
    private array $loaded = [];

    public function __construct(private readonly UtilityCalculator $calculator) {}

    /** @return array{decide: list<UnallocatedItem>, waiting: list<UnallocatedItem>} */
    public function items(): array
    {
        $companyId = $this->companyId();
        $visible = Property::query()->pluck('id')->map(fn ($id) => (int) $id)->flip();
        $rows = $this->balances($companyId)->filter(fn ($row) => $visible->has((int) $row->property_id))->values();

        $result = ['decide' => [], 'waiting' => []];
        foreach ($this->build($companyId, $rows) as $item) {
            $result[$item->reason !== null ? 'decide' : 'waiting'][] = $item;
        }

        return $result;
    }

    /**
     * Редът за сметка и имот, ако иска решение; иначе null. Смята само този
     * ред (бутонът „решение“ не преизчислява целия списък, 12.12.2026).
     */
    public function forDecision(PaidUtilityBill $bill, int $propertyId): ?UnallocatedItem
    {
        $companyId = $this->companyId();
        if (! Property::query()->whereKey($propertyId)->exists()) {
            return null;
        }

        $item = $this->build($companyId, $this->balances($companyId, (int) $bill->id, $propertyId))[0] ?? null;

        return $item !== null && $item->reason !== null ? $item : null;
    }

    private function companyId(): int
    {
        return CompanyScope::restrictedCompanyId() ?? throw new LogicException('Списъкът иска влязъл служител на фирма.');
    }

    /** Салдото по 407 за всяка сметка и имот (само ненулевите), по сметка и имот. */
    private function balances(int $companyId, ?int $billId = null, ?int $propertyId = null): Collection
    {
        return LedgerEntry::query()->withoutGlobalScope(RegistryVisibilityScope::class)
            ->where('company_id', $companyId)->where('account', LedgerAccount::Utility->value)
            ->whereNull('fund_id')->whereNotNull('property_id')->whereNotNull('paid_utility_bill_id')
            ->when($billId !== null, fn ($q) => $q->where('paid_utility_bill_id', $billId)->where('property_id', $propertyId))
            ->groupBy('paid_utility_bill_id', 'property_id')
            // „Платено“ по имота: частта от вноса плюс разбивката по суми (08.12.2026).
            ->selectRaw('paid_utility_bill_id, property_id, SUM(amount) as balance, SUM(CASE WHEN kind IN (?, ?) THEN amount ELSE 0 END) as paid,
                SUM(CASE WHEN kind = ? THEN amount ELSE 0 END) as manager, SUM(CASE WHEN kind = ? THEN amount ELSE 0 END) as manual',
                [LedgerKind::UtilityPaid->value, LedgerKind::UtilitySplit->value, LedgerKind::ManagerCost->value, LedgerKind::ManualOperation->value])
            ->havingRaw('SUM(amount) <> 0')
            ->orderBy('paid_utility_bill_id')->orderBy('property_id')
            ->get();
    }

    /**
     * Редовете за салдата, в същия ред.
     *
     * @return list<UnallocatedItem>
     */
    private function build(int $companyId, Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $this->load($companyId, $rows);
        try {
            // Първо всичко, което не иска делението на сметката; после делението наведнъж.
            $classified = [];
            $pending = [];
            foreach ($rows as $index => $row) {
                $bill = $this->bill((int) $row->paid_utility_bill_id);
                $classified[$index] = $this->classify($bill, (int) $row->property_id);
                if ($classified[$index] === null) {
                    $pending[(int) $bill->id] ??= [$bill, $this->monthFor($bill)];
                }
            }

            $splits = array_combine(array_keys($pending), $this->calculator->forBills(array_values($pending)));
            $items = [];
            foreach ($rows as $index => $row) {
                $bill = $this->bill((int) $row->paid_utility_bill_id);
                $propertyId = (int) $row->property_id;
                $classification = $classified[$index] ?? $this->bySplit($splits[(int) $bill->id], $propertyId, $pending[(int) $bill->id][1]);
                $items[] = $this->item($bill, $propertyId, $classification,
                    Cents::from((string) $row->paid), Cents::from((string) $row->balance), Cents::from((string) $row->manager) + Cents::from((string) $row->manual));
            }

            return $items;
        } finally {
            $this->loaded = [];
        }
    }

    /** Чете наведнъж всичко нужно за редовете. */
    private function load(int $companyId, Collection $rows): void
    {
        $billIds = $rows->pluck('paid_utility_bill_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $propertyIds = $rows->pluck('property_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $key = fn ($billId, $propertyId) => $billId.':'.$propertyId;

        $decisions = UtilityDecision::query()->withoutGlobalScope(RegistryVisibilityScope::class)
            ->where('company_id', $companyId)->whereIn('paid_utility_bill_id', $billIds)
            ->whereNull('cancelled_at')->orderBy('id')->get();
        $nextTenant = $decisions->where('kind', UtilityDecision::NEXT_TENANT)->pluck('id')->all();

        $this->loaded = [
            'bills' => PaidUtilityBill::query()->withoutGlobalScope(RegistryVisibilityScope::class)
                ->with(['account' => fn ($q) => $q->withoutGlobalScope(RegistryVisibilityScope::class)->with('provider')])
                ->where('company_id', $companyId)->whereIn('id', $billIds)->get()->keyBy('id'),
            'decisions' => $decisions->groupBy(fn ($d) => $key($d->paid_utility_bill_id, $d->property_id)),
            // Месецът на реда в таблицата за всяко решение „към следващия наемател“ (първият ред).
            'decisionMonths' => $nextTenant === [] ? collect() : ChargeDraft::query()->withoutGlobalScope(RegistryVisibilityScope::class)
                ->where('company_id', $companyId)->whereIn('utility_decision_id', $nextTenant)->orderBy('id')
                ->get(['utility_decision_id', 'month'])->groupBy('utility_decision_id')->map(fn ($group) => $group->first()->month),
            'drafts' => ChargeDraft::query()->withoutGlobalScope(RegistryVisibilityScope::class)
                ->where('company_id', $companyId)->whereIn('paid_utility_bill_id', $billIds)->get()
                ->groupBy(fn ($row) => $key($row->paid_utility_bill_id, $row->property_id)),
            'issuedIn' => StatementLine::query()->withoutGlobalScope(RegistryVisibilityScope::class)
                ->where('statement_lines.company_id', $companyId)->whereIn('paid_utility_bill_id', $billIds)
                ->join('statements', 'statements.id', '=', 'statement_lines.statement_id')
                ->groupBy('statement_lines.paid_utility_bill_id', 'statement_lines.property_id')
                ->selectRaw('statement_lines.paid_utility_bill_id, statement_lines.property_id, MAX(statements.month) as month')
                ->get()->mapWithKeys(fn ($row) => [$key($row->paid_utility_bill_id, $row->property_id) => $row->month]),
            'locked' => PeriodLock::query()->pluck('month')->map(fn ($month) => CarbonImmutable::parse($month)->toDateString())->flip(),
            'lastGenerated' => ChargeMonth::query()->max('month'),
            'leaseLines' => DB::table('lease_contract_lines as l')
                ->join('lease_contracts as c', 'c.id', '=', 'l.lease_contract_id')
                ->where('l.company_id', $companyId)->whereIn('l.property_id', $propertyIds)
                ->whereNull('c.archived_at')
                ->get(['l.lease_contract_id', 'l.property_id', 'l.valid_from'])
                ->groupBy(fn ($line) => (int) $line->property_id),
        ];
    }

    private function bill(int $billId): PaidUtilityBill
    {
        return $this->loaded['bills'][$billId] ?? throw (new ModelNotFoundException)->setModel(PaidUtilityBill::class, [$billId]);
    }

    private function isLocked(CarbonImmutable $month): bool
    {
        return $this->loaded['locked']->has($month->toDateString());
    }

    /**
     * @param  array{0: ?string, 1: ?string, 2: ?CarbonImmutable, 3: ?UtilityDecision}  $classification
     */
    private function item(PaidUtilityBill $bill, int $propertyId, array $classification, int $paid, int $balance, int $manager): UnallocatedItem
    {
        [$from, $to] = UtilityCalculator::period($bill->account, $bill->paid_at);
        $charged = $paid - $balance + $manager; // начисленото на наематели (без решенията и ръчните операции, 05.12.2026)

        [$reason, $waiting, $month, $decision] = $classification;

        return new UnallocatedItem(
            $bill, $propertyId, $from, $to,
            Cents::format($paid), Cents::format($charged), Cents::format($balance),
            $charged === 0 ? 'not_charged' : 'partly',
            $reason, $waiting, $month,
            $reason === 'deadline_passed' ? UtilityDecision::MANAGER : null,
            $reason === null ? [] : $this->nextLeases($propertyId, $to),
            $decision,
        );
    }

    /**
     * Причина, чакане, месец, решение; null, ако зависи от делението на сметката.
     *
     * @return array{0: ?string, 1: ?string, 2: ?CarbonImmutable, 3: ?UtilityDecision}|null
     */
    private function classify(PaidUtilityBill $bill, int $propertyId): ?array
    {
        $key = $bill->id.':'.$propertyId;

        // Решено „към следващия наемател“ и още не е в издаден месец.
        foreach ($this->loaded['decisions'][$key] ?? [] as $decision) {
            if ($decision->kind !== UtilityDecision::NEXT_TENANT) {
                continue;
            }
            $draftMonth = $this->loaded['decisionMonths'][$decision->id] ?? null;
            $draftMonth = $draftMonth === null ? null : CarbonImmutable::parse($draftMonth);
            if ($draftMonth === null || ! $this->isLocked($draftMonth)) {
                return [null, 'next_tenant', $draftMonth, $decision];
            }
        }

        // В работната таблица: последният месец, в който е.
        $drafts = $this->loaded['drafts'][$key] ?? collect();
        if ($drafts->isNotEmpty()) {
            $month = CarbonImmutable::parse($drafts->max(fn ($row) => $row->month->toDateString()));
            if (! $this->isLocked($month)) {
                return [null, 'worksheet', $month, null];
            }
            $last = $drafts->filter(fn ($row) => $row->month->isSameDay($month));

            return match (true) {
                $last->contains(fn ($row) => $row->removed_at !== null) => ['removed', null, $month, null],
                $last->contains(fn ($row) => $row->edited_at !== null && Cents::from($row->amount) < Cents::from((string) ($row->proposed_amount ?? $row->amount))) => ['reduced', null, $month, null],
                default => ['partial', null, $month, null],
            };
        }

        // Само с „Издай сега“ (без ред в таблицата): частично, щом месецът е издаден или е прескочен.
        $issuedIn = $this->loaded['issuedIn'][$key] ?? null;
        if ($issuedIn !== null) {
            $month = CarbonImmutable::parse($issuedIn);
            $last = $this->loaded['lastGenerated'];
            $skipped = $last !== null && CarbonImmutable::parse($last)->toDateString() > $month->toDateString();

            return $this->isLocked($month) || $skipped ? ['partial', null, $month, null] : [null, 'month', $month, null];
        }

        return null;
    }

    /**
     * Още в никоя таблица: месецът, в който би влязла; празен имот или минал срок искат решение.
     *
     * @param  list<UtilitySplit>  $splits
     */
    private function bySplit(array $splits, int $propertyId, CarbonImmutable $month): array
    {
        foreach ($splits as $split) {
            if ($split->propertyId === $propertyId && in_array($split->reason, ['vacant', 'deadline_passed'], true)) {
                return [$split->reason, null, $month, null];
            }
        }

        return [null, 'month', $month, null];
    }

    /** Месецът, в който сметката би влязла: месецът на плащане или първият след последния издаден. */
    private function monthFor(PaidUtilityBill $bill): CarbonImmutable
    {
        $paid = CarbonImmutable::create($bill->paid_at->year, $bill->paid_at->month, 1)->startOfDay();
        $lastLocked = $this->loaded['locked']->keys()->max();
        $next = $lastLocked === null ? null : CarbonImmutable::parse($lastLocked)->startOfMonth()->addMonth();

        return $next !== null && $next->gt($paid) ? $next : $paid;
    }

    /** @return list<int> неархивираните договори за наем, чийто ред за имота започва след периода */
    private function nextLeases(int $propertyId, CarbonImmutable $periodTo): array
    {
        $after = $periodTo->toDateString();
        $first = [];
        foreach ($this->loaded['leaseLines'][$propertyId] ?? [] as $line) {
            $from = CarbonImmutable::parse($line->valid_from)->toDateString();
            if ($from > $after) {
                $id = (int) $line->lease_contract_id;
                $first[$id] = isset($first[$id]) ? min($first[$id], $from) : $from;
            }
        }
        uksort($first, fn ($a, $b) => [$first[$a], $a] <=> [$first[$b], $b]);

        return array_keys($first);
    }
}
