<?php

namespace App\Services\Payments;

use App\Enums\LedgerKind;
use App\Enums\ManualAccount;
use App\Models\AuditLog;
use App\Models\Fund;
use App\Models\LeaseContract;
use App\Models\LedgerEntry;
use App\Models\ManualOperation;
use App\Models\OpeningImport;
use App\Models\OwnerContract;
use App\Models\Scopes\CompanyScope;
use App\Models\Scopes\RegistryVisibilityScope;
use App\Models\UtilityAccount;
use App\Services\Charges\Cents;
use App\Services\Charges\Ledger;
use App\Services\Utilities\UtilityMovements;
use App\Support\BgDate;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\ValidationException;

/**
 * Ръчна операция (PROJECT.md, т. 8, 05.12.2026): общ инструмент за случаи
 * извън предвидените, като ръчна операция в Микроинвест.
 *
 * - сметки „дебит – кредит“ от тези, които програмата познава (ManualAccount);
 *   поне едната страна е от книгата и двете страни не са едно и също;
 * - аналитиката се избира: договор и имот (418, 491, 408; имотът е в договора),
 *   абонат (407; не архивиран и не към фонд; при няколко имота — един от тях;
 *   по избор платена сметка на абоната — тогава и в „Неразпределени“),
 *   фонд (не архивиран);
 * - датата не е в бъдещето и не е преди началните салда;
 * - страните от книгата са записи с вид „ръчна операция“ за месеца на датата;
 * - „влиза в експорта“: по подразбиране не, ако едната страна е каса или банка;
 * - сторно с причина, само веднъж, на датата на сторното;
 * - само администраторът на фирмата; всяка операция и сторно — в журнала.
 */
final class ManualOperationService
{
    private const SIDES = ['debit', 'credit'];

    private const ANALYTICS = ManualOperation::ANALYTICS;

    private function companyId(): int
    {
        return CompanyScope::restrictedCompanyId() ?? throw new \LogicException('Ръчната операция иска влязъл служител на фирма.');
    }

    private function authorize(): void
    {
        if (! Auth::user()?->is_company_admin) {
            throw new AuthorizationException(__('manual.errors.admin_only'));
        }
    }

    /** По подразбиране влиза в експорта, освен ако едната страна е каса или банка. */
    public static function defaultInExport(string $debit, string $credit): bool
    {
        return ! (ManualAccount::tryFrom($debit)?->isMoney() || ManualAccount::tryFrom($credit)?->isMoney());
    }

    /** Датата, преди която не се прави операция: на действащите начални салда (или null). */
    public function earliestDate(): ?CarbonImmutable
    {
        $asOf = OpeningImport::query()->whereNull('reversal_of_id')
            ->whereNotIn('id', OpeningImport::query()->whereNotNull('reversal_of_id')->select('reversal_of_id'))
            ->orderByDesc('id')->value('as_of');

        return $asOf === null ? null : CarbonImmutable::parse($asOf)->startOfDay();
    }

    /**
     * Проверка; всички грешки наведнъж.
     *
     * @return array{operated_on: CarbonImmutable, cents: int, reason: string, in_export: bool,
     *     sides: array<string, array{account: ManualAccount, values: array<string, ?int>}>}
     */
    public function validate(array $data): array
    {
        $errors = new MessageBag;

        $date = BgDate::parse($data['operated_on'] ?? null);
        $earliest = $this->earliestDate();
        if ($date === null) {
            $errors->add('operated_on', __('manual.errors.date'));
        } elseif ($date->gt(CarbonImmutable::today())) {
            $errors->add('operated_on', __('manual.errors.future'));
        } elseif ($earliest !== null && $date->lt($earliest)) {
            $errors->add('operated_on', __('manual.errors.before_opening', ['date' => $earliest->format('d.m.Y')]));
        }

        $cents = $this->amount($data['amount'] ?? null);
        if ($cents === null || $cents <= 0) {
            $errors->add('amount', __('manual.errors.amount'));
        }

        $reason = $this->text($data['reason'] ?? null, 500);
        $reason ?? $errors->add('reason', __('manual.errors.reason'));

        $sides = [];
        foreach (self::SIDES as $side) {
            $input = (array) ($data[$side] ?? []);
            $account = ManualAccount::tryFrom((string) ($input['account'] ?? ''));
            if ($account === null) {
                $errors->add($side.'.account', __('manual.errors.account'));
                continue;
            }
            $values = $this->analytics($side, $account, $input, $errors);
            if ($values !== null) {
                $sides[$side] = ['account' => $account, 'values' => $values];
            }
        }

        if (count($sides) === 2) {
            [$debit, $credit] = [$sides['debit'], $sides['credit']];
            if (! $debit['account']->inLedger() && ! $credit['account']->inLedger()) {
                $errors->add('credit.account', __('manual.errors.no_ledger_side'));
            } elseif ($debit['account'] === $credit['account'] && $debit['values'] == $credit['values']) {
                $errors->add('credit.account', __('manual.errors.same_side'));
            }
        }

        if ($errors->isNotEmpty()) {
            throw ValidationException::withMessages($errors->toArray());
        }

        $inExport = array_key_exists('in_export', $data) && $data['in_export'] !== null && $data['in_export'] !== ''
            ? filter_var($data['in_export'], FILTER_VALIDATE_BOOLEAN)
            : self::defaultInExport($sides['debit']['account']->value, $sides['credit']['account']->value);

        return ['operated_on' => $date, 'cents' => $cents, 'reason' => $reason, 'in_export' => $inExport, 'sides' => $sides];
    }

    public function record(array $data): ManualOperation
    {
        $this->authorize();

        return DB::transaction(function () use ($data) {
            Ledger::lockCompany($this->companyId());
            $valid = $this->validate($data);

            $operation = new ManualOperation;
            $fill = [
                'number' => $this->nextNumber(), 'operated_on' => $valid['operated_on'], 'amount' => Cents::format($valid['cents']),
                'reason' => $valid['reason'], 'in_export' => $valid['in_export'], 'created_by' => Auth::id(), 'created_at' => now(),
            ];
            foreach ($valid['sides'] as $side => ['account' => $account, 'values' => $values]) {
                $fill[$side.'_account'] = $account->value;
                foreach ($values as $column => $value) {
                    $fill[$side.'_'.$column] = $value;
                }
            }
            $operation->forceFill($fill)->save();

            $this->book($operation, 1);
            $this->journal($operation, 'created', [
                'number' => $operation->number, 'operated_on' => $operation->operated_on->toDateString(), 'amount' => (string) $operation->amount,
                'debit' => $this->describe($operation, 'debit'), 'credit' => $this->describe($operation, 'credit'),
                'in_export' => $operation->in_export ? 'да' : 'не', 'reason' => $operation->reason,
            ]);

            return $operation;
        });
    }

    /** Сторно: нова операция със същите страни, с обратен знак в книгата, на днешната дата; само веднъж и не на сторно. */
    public function reverse(ManualOperation $operation, ?string $reason): ManualOperation
    {
        $this->authorize();
        $reason = $this->text($reason, 500);
        if ($reason === null) {
            throw ValidationException::withMessages(['reason' => __('manual.errors.reversal_reason')]);
        }
        if ($operation->isReversal()) {
            throw ValidationException::withMessages(['reason' => __('manual.errors.is_reversal')]);
        }

        return DB::transaction(function () use ($operation, $reason) {
            Ledger::lockCompany($this->companyId());
            if (ManualOperation::query()->where('reversal_of_id', $operation->id)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['reason' => __('manual.errors.already_reversed')]);
            }

            $fill = ['number' => $this->nextNumber(), 'operated_on' => CarbonImmutable::today(), 'reversal_of_id' => $operation->id,
                'reversal_reason' => $reason, 'created_by' => Auth::id(), 'created_at' => now()];
            foreach (['amount', 'reason', 'in_export'] as $column) {
                $fill[$column] = $operation->getRawOriginal($column);
            }
            foreach (self::SIDES as $side) {
                $fill[$side.'_account'] = $operation->{$side.'_account'};
                foreach (self::ANALYTICS as $column) {
                    $fill[$side.'_'.$column] = $operation->{$side.'_'.$column};
                }
            }
            $reversal = new ManualOperation;
            $reversal->forceFill($fill)->save();

            $this->book($reversal, -1);
            $this->journal($reversal, 'reversed', [
                'number' => $reversal->number, 'reversal_of' => $operation->number, 'operated_on' => $reversal->operated_on->toDateString(),
                'amount' => (string) $reversal->amount, 'reason' => $reason,
            ]);

            return $reversal;
        });
    }

    /** Записите в книгата за страните от книгата; при сторно — с обратен знак. */
    private function book(ManualOperation $operation, int $direction): void
    {
        $cents = Cents::from((string) $operation->amount);
        $month = $operation->operated_on->startOfMonth();
        foreach (self::SIDES as $side) {
            $account = ManualAccount::from($operation->{$side.'_account'});
            if (! $account->inLedger()) {
                continue;
            }
            $values = $operation->side($side);
            $sign = $account->debitSign() * ($side === 'debit' ? 1 : -1) * $direction;
            $attributes = [
                'account' => $account->ledgerAccount(), 'type' => $account->chargeType(), 'manual_operation_id' => $operation->id,
                'lease_contract_id' => $values['lease_contract_id'], 'owner_contract_id' => $values['owner_contract_id'],
                'property_id' => $values['property_id'], 'fund_id' => $values['fund_id'], 'paid_utility_bill_id' => $values['paid_utility_bill_id'],
                'reason' => $operation->reason,
            ];
            if ($values['lease_contract_id'] !== null) {
                $attributes['tenant_id'] = LeaseContract::query()->withoutGlobalScopes()->where('company_id', $operation->company_id)
                    ->whereKey($values['lease_contract_id'])->value('tenant_id');
            }
            if ($values['owner_contract_id'] !== null) {
                $attributes['owner_id'] = OwnerContract::query()->withoutGlobalScopes()->where('company_id', $operation->company_id)
                    ->whereKey($values['owner_contract_id'])->value('owner_id');
            }
            Ledger::book($month, LedgerKind::ManualOperation, $attributes, $sign * $cents);
        }
    }

    /**
     * Аналитиката на една страна: проверена и попълнена (имотът на абонат с един имот).
     *
     * @return array<string, ?int>|null
     */
    private function analytics(string $side, ManualAccount $account, array $input, MessageBag $errors): ?array
    {
        $values = array_fill_keys(self::ANALYTICS, null);
        $id = fn (string $key) => is_numeric($input[$key] ?? null) ? (int) $input[$key] : null;
        $property = $id('property_id');

        switch ($account) {
            case ManualAccount::Tenant:
            case ManualAccount::Deposit:
                $lease = $id('lease_contract_id') === null ? null
                    : LeaseContract::query()->withoutGlobalScope(RegistryVisibilityScope::class)->find($id('lease_contract_id'));
                if ($lease === null) {
                    $errors->add($side.'.lease_contract_id', __('manual.errors.lease'));

                    return null;
                }
                $properties = DB::table('lease_contract_lines')->where('company_id', $lease->company_id)->where('lease_contract_id', $lease->id)->pluck('property_id');
                if ($property === null || ! $properties->contains($property)) {
                    $errors->add($side.'.property_id', __('manual.errors.property'));

                    return null;
                }

                return ['lease_contract_id' => $lease->id, 'property_id' => $property] + $values;

            case ManualAccount::Owner:
                $contract = $id('owner_contract_id') === null ? null
                    : OwnerContract::query()->withoutGlobalScope(RegistryVisibilityScope::class)->find($id('owner_contract_id'));
                if ($contract === null) {
                    $errors->add($side.'.owner_contract_id', __('manual.errors.owner_contract'));

                    return null;
                }
                $properties = DB::table('owner_contract_lines')->where('company_id', $contract->company_id)->where('owner_contract_id', $contract->id)->pluck('property_id');
                if ($property === null || ! $properties->contains($property)) {
                    $errors->add($side.'.property_id', __('manual.errors.property'));

                    return null;
                }

                return ['owner_contract_id' => $contract->id, 'property_id' => $property] + $values;

            case ManualAccount::Utility:
                $meter = $id('utility_account_id') === null ? null
                    : UtilityAccount::query()->withoutGlobalScope(RegistryVisibilityScope::class)->find($id('utility_account_id'));
                if ($meter === null || $meter->archived_at !== null || $meter->fund_id !== null) {
                    $errors->add($side.'.utility_account_id', __($meter?->fund_id !== null ? 'manual.errors.meter_in_fund' : 'manual.errors.meter'));

                    return null;
                }
                $properties = DB::table('utility_account_properties')->where('company_id', $meter->company_id)->where('utility_account_id', $meter->id)->pluck('property_id');
                if ($property === null && $properties->count() === 1) {
                    $property = (int) $properties->first();
                }
                if ($property === null || ! $properties->contains($property)) {
                    $errors->add($side.'.property_id', __('manual.errors.meter_property'));

                    return null;
                }

                // Платената сметка (по избор): на същия абонат и с дял за имота (05.12.2026).
                $bill = null;
                if (! in_array($input['paid_utility_bill_id'] ?? null, [null, ''], true)) {
                    $bill = $id('paid_utility_bill_id') === null ? null : DB::table('paid_utility_bills')->where('company_id', $meter->company_id)
                        ->where('utility_account_id', $meter->id)->where('id', $id('paid_utility_bill_id'))->value('id');
                    if ($bill === null) {
                        $errors->add($side.'.paid_utility_bill_id', __('manual.errors.bill'));

                        return null;
                    }
                    // Отменената сметка не се избира (10.12.2026).
                    if (DB::table('paid_utility_bill_cancellations')->where('company_id', $meter->company_id)->where('paid_utility_bill_id', $bill)->exists()) {
                        $errors->add($side.'.paid_utility_bill_id', __('manual.errors.bill_cancelled'));

                        return null;
                    }
                }

                return ['utility_account_id' => $meter->id, 'property_id' => $property, 'paid_utility_bill_id' => $bill === null ? null : (int) $bill] + $values;

            case ManualAccount::Fund:
                $fund = $id('fund_id') === null ? null : Fund::query()->withoutGlobalScope(RegistryVisibilityScope::class)->find($id('fund_id'));
                if ($fund === null || $fund->isArchived()) {
                    $errors->add($side.'.fund_id', __('manual.errors.fund'));

                    return null;
                }

                return ['fund_id' => $fund->id] + $values;

            default:
                return $values; // каса, банка, приход, разход: без аналитика
        }
    }

    /**
     * Преглед преди запис (стъпка 3): салдото на всяка страна от книгата преди и
     * след операцията, в центове, със знака на книгата. Каса, банка, приход и
     * разход не са в книгата. Нищо не записва.
     *
     * @param  array{cents: int, sides: array<string, array{account: ManualAccount, values: array<string, ?int>}>}  $valid  от validate()
     * @return list<array{side: string, account: ManualAccount, scope: ?string, before: int, after: int}>
     */
    public function balances(array $valid): array
    {
        $rows = [];
        foreach ($valid['sides'] as $side => ['account' => $account, 'values' => $values]) {
            if (! $account->inLedger()) {
                continue;
            }
            $query = LedgerEntry::query()->withoutGlobalScope(RegistryVisibilityScope::class)->where('company_id', $this->companyId())
                ->where('account', $account->ledgerAccount()->value);
            match ($account) {
                ManualAccount::Tenant, ManualAccount::Deposit => $query->where('lease_contract_id', $values['lease_contract_id']),
                ManualAccount::Owner => $query->where('owner_contract_id', $values['owner_contract_id']),
                ManualAccount::Fund => $query->where('fund_id', $values['fund_id']),
                default => $query->where('property_id', $values['property_id'])->whereNull('fund_id'),
            };
            $before = Cents::from((string) ($query->sum('amount') ?: '0'));
            $scope = null;
            // 407 (08.12.2026): салдото на избрания абонат и имот, както в „Движение по 407“;
            // без абонат — на целия имот, с надпис.
            if ($account === ManualAccount::Utility) {
                $meter = $values['utility_account_id'] === null ? null
                    : UtilityAccount::query()->withoutGlobalScope(RegistryVisibilityScope::class)->find($values['utility_account_id']);
                $property = DB::table('properties')->where('company_id', $this->companyId())->where('id', $values['property_id'])->value('number');
                if ($meter !== null) {
                    $before = app(UtilityMovements::class)->balanceOf($meter, (int) $values['property_id']);
                    $scope = __('manual.screen.scope_meter', ['meter' => $meter->number, 'property' => $property]);
                } else {
                    $scope = __('manual.screen.scope_property', ['property' => $property]);
                }
            }
            $change = $account->debitSign() * ($side === 'debit' ? 1 : -1) * $valid['cents'];
            $rows[] = ['side' => $side, 'account' => $account, 'scope' => $scope, 'before' => $before, 'after' => $before + $change];
        }

        return $rows;
    }

    /** Кратко описание на страната за журнала и екрана, например „418 / договор 15 / имот 601“. */
    public function describe(ManualOperation $operation, string $side): string
    {
        $account = ManualAccount::from($operation->{$side.'_account'});
        $values = $operation->side($side);
        $number = fn (string $table, ?int $id) => $id === null ? null
            : DB::table($table)->where('company_id', $operation->company_id)->where('id', $id)->value('number');
        $parts = [$account->label()];
        foreach (['lease_contract_id' => 'lease_contracts', 'owner_contract_id' => 'owner_contracts', 'utility_account_id' => 'utility_accounts',
            'fund_id' => 'funds', 'property_id' => 'properties'] as $column => $table) {
            if ($values[$column] !== null) {
                $parts[] = __('manual.journal.'.$column, ['number' => $number($table, $values[$column])]);
            }
        }

        return implode(' / ', $parts);
    }

    private function journal(ManualOperation $operation, string $event, array $values): void
    {
        AuditLog::query()->make()->forceFill([
            'company_id' => $operation->company_id,
            'user_id' => Auth::id(),
            'auditable_type' => $operation->getTable(),
            'auditable_id' => $operation->id,
            'event' => $event,
            'changes' => array_map(fn ($value) => ['old' => null, 'new' => $value], $values),
        ])->save();
    }

    private function nextNumber(): int
    {
        return (int) ManualOperation::query()->max('number') + 1;
    }

    /** Сума в центове; null при грешка. */
    private function amount(mixed $value): ?int
    {
        $text = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], trim((string) $value));

        return preg_match('/^\d{1,10}(\.\d{1,2})?$/', $text) ? Cents::from($text) : null;
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
