<?php

namespace App\Services\Payments;

use App\Enums\ChargeType;
use App\Enums\LedgerAccount;
use App\Enums\LedgerKind;
use App\Services\Charges\Cents;
use Illuminate\Support\Facades\DB;

/**
 * Разнасянето на плащанията по един договор за наем (PROJECT.md, „Плащания и
 * салда“, 26.11.2026). Смята се от книгата, не се записва:
 *
 * - дълговете са начисленията по 418 (без плащанията), събрани по месец,
 *   известие, вид и имот; редът е: първо най-старият месец, после известието, а
 *   в едно известие наем → битови сметки и такси → неустойка и „Друго“ →
 *   депозит; при равни — по номер на имота;
 * - плащанията (и корекциите с минус) образуват „наличното“, което покрива
 *   дълговете по този ред; останалото е надплатено;
 * - ръчната операция по 418 (05.12.2026): всеки запис отделно; с плюс е нов
 *   дълг (на реда на „Друго“); с минус се брои като плащане, а щом е показана в
 *   известие (отделен ред) — първо погасява дълговете на това известие, както
 *   редът с минус в него; остатъкът отива в наличното.
 */
final class Allocation
{
    /** Редът на видовете в едно известие. */
    public static function rank(string $type): int
    {
        return match ($type) {
            ChargeType::Opening->value, ChargeType::Rent->value => 0,
            ChargeType::Utility->value, ChargeType::FixedFee->value => 1,
            ChargeType::Penalty->value, ChargeType::Other->value => 2,
            ChargeType::Deposit->value => 3,
            default => 4,
        };
    }

    /**
     * @return array{debts: list<array{month: string, statement_id: ?int, type: string, property_id: int, amount: int, paid: int}>, available: int,
     *     credits: array<int, int>}
     *     available — неизползваното от плащанията (надплатено), в центове; credits — ръчните операции с минус по известие (положителни центове)
     */
    public function forLease(int $companyId, int $leaseId): array
    {
        $entries = DB::table('ledger_entries')->where('company_id', $companyId)->where('lease_contract_id', $leaseId)
            ->where('account', LedgerAccount::Tenant->value)->get(['id', 'month', 'statement_id', 'type', 'property_id', 'amount', 'kind']);
        // В кое известие е показана всяка ръчна операция (05.12.2026).
        $shownIn = DB::table('statement_lines')->where('company_id', $companyId)
            ->whereIn('ledger_entry_id', $entries->where('kind', LedgerKind::ManualOperation->value)->pluck('id'))->pluck('statement_id', 'ledger_entry_id');
        $credits = [];
        $numbers = DB::table('properties')->where('company_id', $companyId)->whereIn('id', $entries->pluck('property_id')->unique())->pluck('number', 'id');
        $statements = DB::table('statements')->where('company_id', $companyId)->whereIn('id', $entries->pluck('statement_id')->filter()->unique())->pluck('number', 'id');

        $groups = [];
        $available = 0;
        $prepaid = []; // начален депозит: начислен и внесен (имот => [месец, центове])
        foreach ($entries as $e) {
            $cents = Cents::from((string) $e->amount);
            if ($e->kind === LedgerKind::ManualOperation->value) {
                $statementId = isset($shownIn[$e->id]) ? (int) $shownIn[$e->id] : null;
                if ($cents < 0 && $statementId !== null) {
                    $credits[$statementId] = ($credits[$statementId] ?? 0) - $cents; // ред с минус в известието
                } elseif ($cents < 0) {
                    $available -= $cents; // още не е показана: като плащане
                } else {
                    $groups['m'.$e->id] = ['month' => (string) $e->month, 'statement_id' => $statementId, 'type' => ChargeType::Other->value,
                        'property_id' => (int) $e->property_id, 'amount' => $cents, 'paid' => 0];
                }
                continue;
            }
            // Прихванатото от депозита (26.11.2026) погасява дълга като плащане.
            if (in_array($e->kind, [LedgerKind::Payment->value, LedgerKind::PaymentReversal->value, LedgerKind::DepositOffset->value], true)) {
                $available -= $cents;
                continue;
            }
            // Начален депозит (26.11.2026): двойката 418 + / 418 − се брои за платен депозит, извън разнасянето.
            $opening = in_array($e->kind, [LedgerKind::Opening->value, LedgerKind::OpeningReversal->value], true);
            if ($opening && $e->type === ChargeType::Deposit->value) {
                $chargeSide = ($e->kind === LedgerKind::Opening->value) === ($cents > 0);
                if ($chargeSide) {
                    $prepaid[$e->property_id] = [(string) $e->month, ($prepaid[$e->property_id][1] ?? 0) + $cents];
                }
                continue;
            }
            $key = $e->month.'|'.($e->statement_id ?? 0).'|'.$e->type.'|'.$e->property_id;
            $groups[$key] ??= ['month' => (string) $e->month, 'statement_id' => $e->statement_id ? (int) $e->statement_id : null,
                'type' => $e->type, 'property_id' => (int) $e->property_id, 'amount' => 0, 'paid' => 0];
            $groups[$key]['amount'] += $cents;
        }

        $debts = [];
        foreach ($groups as $group) {
            if ($group['amount'] < 0) {
                $available -= $group['amount']; // корекция в полза на наемателя
            } elseif ($group['amount'] > 0) {
                $debts[] = $group;
            }
        }
        usort($debts, fn ($a, $b) => [$a['month'], $statements[$a['statement_id']] ?? PHP_INT_MAX, self::rank($a['type']), $numbers[$a['property_id']] ?? 0]
            <=> [$b['month'], $statements[$b['statement_id']] ?? PHP_INT_MAX, self::rank($b['type']), $numbers[$b['property_id']] ?? 0]);

        // Ред с минус в известие: първо дълговете на същото известие, остатъкът — в наличното.
        $left = $credits;
        foreach ($debts as $i => $debt) {
            $id = $debt['statement_id'];
            if ($id !== null && ($left[$id] ?? 0) > 0) {
                $take = min($debt['amount'], $left[$id]);
                $debts[$i]['paid'] = $take;
                $left[$id] -= $take;
            }
        }
        $available += array_sum($left);

        foreach ($debts as $i => $debt) {
            $paid = max(0, min($debt['amount'] - $debts[$i]['paid'], $available));
            $debts[$i]['paid'] += $paid;
            $available -= $paid;
        }
        foreach ($prepaid as $propertyId => [$month, $cents]) {
            if ($cents > 0) {
                $debts[] = ['month' => $month, 'statement_id' => null, 'type' => ChargeType::Deposit->value, 'property_id' => (int) $propertyId, 'amount' => $cents, 'paid' => $cents];
            }
        }

        return ['debts' => $debts, 'available' => $available, 'credits' => $credits];
    }

    /**
     * Платеното по известие (за договорите на известията): известие => [сума, платено] в центове.
     * Корекциите без известие не са в нито едно известие.
     *
     * @param  iterable<\App\Models\Statement>  $statements
     * @return array<int, array{amount: int, paid: int}>
     */
    public function byStatement(int $companyId, iterable $statements): array
    {
        $result = [];
        foreach (collect($statements)->pluck('lease_contract_id')->unique() as $leaseId) {
            $state = $this->forLease($companyId, (int) $leaseId);
            foreach ($state['debts'] as $debt) {
                if ($debt['statement_id'] === null) {
                    continue;
                }
                $result[$debt['statement_id']] ??= ['amount' => 0, 'paid' => 0];
                $result[$debt['statement_id']]['amount'] += $debt['amount'];
                $result[$debt['statement_id']]['paid'] += $debt['paid'];
            }
            // Ред с минус в известието (ръчна операция, 05.12.2026): сумата е с него, а платеното — без погасеното от него.
            foreach ($state['credits'] as $statementId => $cents) {
                if (! isset($result[$statementId])) {
                    continue;
                }
                $applied = min($cents, $result[$statementId]['amount']);
                $result[$statementId]['amount'] -= $cents;
                $result[$statementId]['paid'] -= $applied;
            }
        }

        return $result;
    }

    /** Внесеният депозит по договора: покритото от разнасянето по редовете „депозит“, в центове. */
    public function depositPaid(int $companyId, int $leaseId): int
    {
        return array_sum(array_map(fn ($debt) => $debt['type'] === ChargeType::Deposit->value ? $debt['paid'] : 0,
            $this->forLease($companyId, $leaseId)['debts']));
    }

    /**
     * Как се разделя ново плащане по имотите: по неплатените дългове в реда на
     * разнасянето; остатъкът (надплатено) — към първия имот на договора.
     *
     * @return array<int, int> имот => центове
     */
    public function split(int $companyId, int $leaseId, int $cents): array
    {
        $state = $this->forLease($companyId, $leaseId);
        $split = [];
        $left = $cents;
        foreach ($state['debts'] as $debt) {
            $open = $debt['amount'] - $debt['paid'];
            if ($open <= 0 || $left <= 0) {
                continue;
            }
            $take = min($open, $left);
            $split[$debt['property_id']] = ($split[$debt['property_id']] ?? 0) + $take;
            $left -= $take;
        }
        if ($left > 0) {
            $first = (int) DB::table('lease_contract_lines')->where('company_id', $companyId)->where('lease_contract_id', $leaseId)
                ->orderBy('valid_from')->orderBy('id')->value('property_id');
            $split[$first] = ($split[$first] ?? 0) + $left;
        }

        return $split;
    }
}
