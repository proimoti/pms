<?php

namespace Tests\Feature\Payments;

use App\Enums\LedgerAccount;
use App\Enums\LedgerKind;
use App\Enums\OwnerContractType;
use App\Models\AuditLog;
use App\Models\Fund;
use App\Models\FundProperty;
use App\Models\LeaseContract;
use App\Models\LedgerEntry;
use App\Models\ManualOperation;
use App\Models\OpeningImport;
use App\Models\OwnerContract;
use App\Models\Property;
use App\Models\Provider;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Services\Charges\Issuer;
use App\Services\Charges\MonthWorksheet;
use App\Services\Charges\Reconciliation;
use App\Services\LeaseContractService;
use App\Services\OwnerContractService;
use App\Services\Payments\ManualOperationService;
use App\Services\Utilities\UtilityAccountService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Screens\ScreenTestCase;

/**
 * Ръчна операция (PROJECT.md, т. 8, 05.12.2026), стъпка 1: записът и книгата.
 *
 * Дата, сума, основание и сметки „дебит – кредит“ от тези, които програмата
 * познава: 418, 408, 407 (абонат), фонд, 491, каса, банка, приход (излишъци) и
 * разход (липси). Сметките от книгата получават по един запис, свързан с
 * операцията; каса, банка, приход и разход не са в книгата. Знакът следва
 * книгата: дебит увеличава 418, 407 и фонда и намалява 408 и 491.
 * С каса или банка по подразбиране не влиза в експорта. Сторно с причина, само
 * веднъж. Само администраторът на фирмата; журнал.
 *
 * Пример: договор за наем за № 601 (300) и № 602 (200) от 01.12.2026, договор
 * за управление „Собствен“ за двата, фонд „Вход“ с № 601, абонат за ток на
 * № 602. Декември е издаден. „Днес“ е 10.01.2027. Само измислени данни.
 */
class ManualOperationTest extends ScreenTestCase
{
    private User $user;

    private Property $first;

    private Property $second;

    private LeaseContract $lease;

    private OwnerContract $management;

    private Fund $fund;

    private UtilityAccount $meter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-01-10 12:00:00'));
        $this->user = $this->staff(['is_company_admin' => true]);
        $this->first = $this->record(Property::class, ['number' => 601]);
        $this->second = $this->record(Property::class, ['number' => 602]);
        $tenant = $this->record(Tenant::class, ['name' => 'Борис Измислен']);
        $this->actingAs($this->user);

        $this->management = app(OwnerContractService::class)->create(['type' => OwnerContractType::Own, 'signed_on' => '2026-01-01',
            'lines' => [['property_id' => $this->first->id], ['property_id' => $this->second->id]]]);
        $this->lease = app(LeaseContractService::class)->create(['tenant_id' => $tenant->id, 'signed_on' => '2026-12-01', 'lines' => [
            ['property_id' => $this->first->id, 'rent' => '300'],
            ['property_id' => $this->second->id, 'rent' => '200'],
        ]]);
        app(MonthWorksheet::class)->generate('2026-12');
        app(Issuer::class)->issueMonth('2026-12');

        $this->fund = Fund::query()->create(['name' => 'Вход (измислен)']);
        FundProperty::query()->create(['fund_id' => $this->fund->id, 'property_id' => $this->first->id]);
        $provider = Provider::query()->create(['name' => 'Ток Измислен']);
        $this->meter = app(UtilityAccountService::class)->create(['provider_id' => $provider->id, 'number' => '0077777', 'kind' => 'electricity',
            'billing' => 'actual', 'valid_from' => '2026-12-01', 'properties' => [['property_id' => $this->second->id]]]);
    }

    private function service(): ManualOperationService
    {
        return app(ManualOperationService::class);
    }

    private function lease(Property $property): array
    {
        return ['lease_contract_id' => $this->lease->id, 'property_id' => $property->id];
    }

    private function operation(array $debit, array $credit, array $extra = []): ManualOperation
    {
        return $this->service()->record($extra + [
            'operated_on' => '08.01.2027', 'amount' => '120,50', 'reason' => 'Приключване на фонда (измислено)',
            'debit' => $debit, 'credit' => $credit,
        ]);
    }

    /** Грешките по полета (всички наведнъж) и нищо не е записано. */
    private function errors(array $data): array
    {
        $before = LedgerEntry::query()->count();
        try {
            $this->service()->record($data);
            $this->fail('Очакваше се грешка.');
        } catch (ValidationException $e) {
            $this->assertSame(0, ManualOperation::query()->count());
            $this->assertSame($before, LedgerEntry::query()->count());

            return array_keys($e->errors());
        }
    }

    /** Записите в книгата на операцията: [сметка, вид, имот, договор за наем, договор за управление, фонд, сума]. */
    private function entries(ManualOperation $operation): array
    {
        return LedgerEntry::query()->where('manual_operation_id', $operation->id)->orderBy('id')->get()
            ->map(fn (LedgerEntry $e) => [$e->account instanceof LedgerAccount ? $e->account->value : $e->account,
                $e->kind instanceof LedgerKind ? $e->kind->value : $e->kind, $e->property_id, $e->lease_contract_id, $e->owner_contract_id, $e->fund_id, (string) $e->amount])
            ->all();
    }

    public function test_fund_closing_has_one_ledger_entry_and_the_income_is_outside_the_ledger(): void
    {
        $operation = $this->operation(['account' => 'fund', 'fund_id' => $this->fund->id], ['account' => 'income']);

        $this->assertSame([1, '2027-01-08', '120.50', 'Приключване на фонда (измислено)', 'fund', 'income', true],
            [$operation->number, $operation->operated_on->toDateString(), (string) $operation->amount, $operation->reason,
                $operation->debit_account, $operation->credit_account, $operation->in_export]);
        $this->assertSame([['407', 'manual_operation', null, null, null, $this->fund->id, '120.50']], $this->entries($operation));
        $entry = LedgerEntry::query()->where('manual_operation_id', $operation->id)->sole();
        $this->assertSame(['2027-01-01', 'Приключване на фонда (измислено)'], [$entry->month->toDateString(), $entry->reason]);
    }

    public function test_two_ledger_sides_are_two_linked_entries_with_the_ledger_signs(): void
    {
        // Дебит 418 (наемателят дължи повече), кредит 408 (дължим повече на собственика).
        $operation = $this->operation(['account' => '418'] + $this->lease($this->first),
            ['account' => '408', 'owner_contract_id' => $this->management->id, 'property_id' => $this->first->id]);
        $this->assertSame([
            ['418', 'manual_operation', $this->first->id, $this->lease->id, null, null, '120.50'],
            ['408', 'manual_operation', $this->first->id, null, $this->management->id, null, '120.50'],
        ], $this->entries($operation));

        // Дебит 491 (депозитът намалява), кредит 407 на абоната (намалява).
        $second = $this->operation(['account' => '491'] + $this->lease($this->second),
            ['account' => '407', 'utility_account_id' => $this->meter->id], ['amount' => '10']);
        $this->assertSame([
            ['491', 'manual_operation', $this->second->id, $this->lease->id, null, null, '-10.00'],
            ['407', 'manual_operation', $this->second->id, null, null, null, '-10.00'],
        ], $this->entries($second));
        $this->assertSame(2, $second->number);

        // Дебит 408 (намалява), кредит 418 по друг имот (намалява): прехвърляне.
        $third = $this->operation(['account' => '408', 'owner_contract_id' => $this->management->id, 'property_id' => $this->second->id],
            ['account' => '418'] + $this->lease($this->second), ['amount' => '5']);
        $this->assertSame(['-5.00', '-5.00'], array_column($this->entries($third), 6));
    }

    public function test_export_flag_defaults_to_no_with_cash_or_bank_and_can_be_changed(): void
    {
        $this->assertFalse($this->operation(['account' => 'cash'], ['account' => '418'] + $this->lease($this->first))->in_export);
        $this->assertFalse($this->operation(['account' => '418'] + $this->lease($this->first), ['account' => 'bank'])->in_export);
        $this->assertTrue($this->operation(['account' => 'expense'], ['account' => 'fund', 'fund_id' => $this->fund->id])->in_export);
        $this->assertTrue($this->operation(['account' => 'bank'], ['account' => '418'] + $this->lease($this->first), ['in_export' => '1'])->in_export);
        $this->assertFalse($this->operation(['account' => 'fund', 'fund_id' => $this->fund->id], ['account' => 'income'], ['in_export' => '0'])->in_export);

        $this->assertFalse(ManualOperationService::defaultInExport('bank', '418'));
        $this->assertTrue(ManualOperationService::defaultInExport('418', '408'));
    }

    public function test_every_error_at_once_and_nothing_is_saved(): void
    {
        $this->assertEqualsCanonicalizing(['operated_on', 'amount', 'reason', 'debit.account', 'credit.account'],
            $this->errors(['operated_on' => '', 'amount' => '', 'reason' => '  ', 'debit' => ['account' => 'xxx'], 'credit' => []]));

        $valid = ['operated_on' => '08.01.2027', 'amount' => '10', 'reason' => 'Измислено',
            'debit' => ['account' => 'fund', 'fund_id' => $this->fund->id], 'credit' => ['account' => 'income']];

        foreach (['0', '-5', '10.555', 'десет'] as $amount) {
            $this->assertSame(['amount'], $this->errors(['amount' => $amount] + $valid), $amount);
        }
        // В бъдещето — не.
        $this->assertSame(['operated_on'], $this->errors(['operated_on' => '11.01.2027'] + $valid));
        // Поне едната страна е сметка от книгата.
        $this->assertSame(['credit.account'], $this->errors(['debit' => ['account' => 'cash'], 'credit' => ['account' => 'income']] + $valid));
        // Двете страни не може да са едно и също.
        $this->assertSame(['credit.account'], $this->errors(['credit' => ['account' => 'fund', 'fund_id' => $this->fund->id]] + $valid));
        // Аналитиката е задължителна и трябва да съществува.
        $this->assertSame(['debit.fund_id'], $this->errors(['debit' => ['account' => 'fund']] + $valid));
        $this->assertSame(['debit.lease_contract_id'], $this->errors(['debit' => ['account' => '418', 'lease_contract_id' => 999999, 'property_id' => $this->first->id]] + $valid));
        $this->assertSame(['debit.owner_contract_id'], $this->errors(['debit' => ['account' => '408', 'property_id' => $this->first->id]] + $valid));
        $this->assertSame(['debit.utility_account_id'], $this->errors(['debit' => ['account' => '407']] + $valid));
    }

    public function test_property_must_be_in_the_contract(): void
    {
        $other = $this->record(Property::class, ['number' => 699]);
        $valid = ['operated_on' => '08.01.2027', 'amount' => '10', 'reason' => 'Измислено', 'credit' => ['account' => 'income']];

        $this->assertSame(['debit.property_id'], $this->errors(['debit' => ['account' => '418', 'lease_contract_id' => $this->lease->id, 'property_id' => $other->id]] + $valid));
        $this->assertSame(['debit.property_id'], $this->errors(['debit' => ['account' => '491', 'lease_contract_id' => $this->lease->id]] + $valid));
        $this->assertSame(['debit.property_id'], $this->errors(['debit' => ['account' => '408', 'owner_contract_id' => $this->management->id, 'property_id' => $other->id]] + $valid));
    }

    public function test_407_only_for_a_live_account_outside_a_fund_and_fund_only_when_live(): void
    {
        $valid = ['operated_on' => '08.01.2027', 'amount' => '10', 'reason' => 'Измислено', 'credit' => ['account' => 'income']];

        // Абонат към фонд: операцията е по фонда.
        $inFund = app(UtilityAccountService::class)->create(['provider_id' => $this->meter->provider_id, 'number' => '0088888', 'kind' => 'common',
            'billing' => 'fixed', 'fixed_amount' => '10', 'fund_id' => $this->fund->id, 'valid_from' => '2026-12-01', 'properties' => [['property_id' => $this->first->id]]]);
        $this->assertSame(['debit.utility_account_id'], $this->errors(['debit' => ['account' => '407', 'utility_account_id' => $inFund->id]] + $valid));

        // Архивиран абонат — не.
        $this->meter->forceFill(['archived_at' => now()])->save();
        $this->assertSame(['debit.utility_account_id'], $this->errors(['debit' => ['account' => '407', 'utility_account_id' => $this->meter->id]] + $valid));

        // Архивиран фонд — не.
        $empty = Fund::query()->create(['name' => 'Стар фонд (измислен)']);
        $empty->forceFill(['archived_at' => now()])->save();
        $this->assertSame(['debit.fund_id'], $this->errors(['debit' => ['account' => 'fund', 'fund_id' => $empty->id]] + $valid));
    }

    public function test_common_account_needs_one_of_its_properties(): void
    {
        $common = app(UtilityAccountService::class)->create(['provider_id' => $this->meter->provider_id, 'number' => '0066666', 'kind' => 'electricity',
            'billing' => 'actual', 'valid_from' => '2026-12-01',
            'properties' => [['property_id' => $this->first->id, 'share' => '50'], ['property_id' => $this->second->id, 'share' => '50']]]);
        $valid = ['operated_on' => '08.01.2027', 'amount' => '10', 'reason' => 'Измислено', 'credit' => ['account' => 'income']];

        $this->assertSame(['debit.property_id'], $this->errors(['debit' => ['account' => '407', 'utility_account_id' => $common->id]] + $valid));
        $operation = $this->service()->record(['debit' => ['account' => '407', 'utility_account_id' => $common->id, 'property_id' => $this->first->id]] + $valid);
        $this->assertSame([['407', 'manual_operation', $this->first->id, null, null, null, '10.00']], $this->entries($operation));
        $this->assertSame([$common->id, $this->first->id], [$operation->debit_utility_account_id, $operation->debit_property_id]);
    }

    public function test_date_not_before_the_opening_balances(): void
    {
        OpeningImport::query()->make()->forceFill(['as_of' => '2026-12-31', 'rows_count' => 0, 'created_by' => $this->user->id, 'created_at' => now()])->save();
        $valid = ['amount' => '10', 'reason' => 'Измислено', 'debit' => ['account' => 'fund', 'fund_id' => $this->fund->id], 'credit' => ['account' => 'income']];

        $this->assertSame(['operated_on'], $this->errors(['operated_on' => '30.12.2026'] + $valid));
        $this->assertSame('2026-12-31', $this->service()->record(['operated_on' => '31.12.2026'] + $valid)->operated_on->toDateString());
    }

    public function test_reversed_opening_balances_do_not_limit_the_date(): void
    {
        $import = OpeningImport::query()->make()->forceFill(['as_of' => '2026-12-31', 'rows_count' => 0, 'created_by' => $this->user->id, 'created_at' => now()]);
        $import->save();
        OpeningImport::query()->make()->forceFill(['as_of' => '2026-12-31', 'rows_count' => 0, 'reversal_of_id' => $import->id, 'reason' => 'Х',
            'created_by' => $this->user->id, 'created_at' => now()])->save();

        $operation = $this->service()->record(['operated_on' => '15.12.2026', 'amount' => '10', 'reason' => 'Измислено',
            'debit' => ['account' => 'fund', 'fund_id' => $this->fund->id], 'credit' => ['account' => 'income']]);
        $this->assertSame('2026-12-01', LedgerEntry::query()->where('manual_operation_id', $operation->id)->sole()->month->toDateString());
    }

    public function test_only_the_company_admin(): void
    {
        foreach ([$this->staff(), $this->readOnlyStaff()] as $staff) {
            auth()->logout();
            $this->actingAs($staff);
            try {
                $this->operation(['account' => 'fund', 'fund_id' => $this->fund->id], ['account' => 'income']);
                $this->fail('Очакваше се отказ.');
            } catch (AuthorizationException) {
            }
        }
        $this->assertSame(0, ManualOperation::query()->withoutGlobalScopes()->count());
    }

    public function test_reversal_with_a_reason_only_once_on_the_day_of_the_reversal(): void
    {
        $operation = $this->operation(['account' => '418'] + $this->lease($this->first), ['account' => 'cash'], ['in_export' => '1']);

        foreach (['', '   ', null] as $reason) {
            try {
                $this->service()->reverse($operation, $reason);
                $this->fail('Очакваше се грешка.');
            } catch (ValidationException $e) {
                $this->assertSame(['reason'], array_keys($e->errors()));
            }
        }

        $this->travelTo(CarbonImmutable::parse('2027-02-03 09:00:00'));
        $reversal = $this->service()->reverse($operation, 'Грешен имот (измислено)');
        $this->assertSame([$operation->id, 'Грешен имот (измислено)', '2027-02-03', 2, true, '418', 'cash'],
            [$reversal->reversal_of_id, $reversal->reversal_reason, $reversal->operated_on->toDateString(), $reversal->number, $reversal->in_export,
                $reversal->debit_account, $reversal->credit_account]);
        $this->assertSame([['418', 'manual_operation', $this->first->id, $this->lease->id, null, null, '-120.50']], $this->entries($reversal));
        $this->assertSame('2027-02-01', LedgerEntry::query()->where('manual_operation_id', $reversal->id)->sole()->month->toDateString());
        $this->assertSame(0.0, (float) LedgerEntry::query()->where('kind', 'manual_operation')->sum('amount'));

        foreach ([$operation, $reversal] as $again) {
            try {
                $this->service()->reverse($again->fresh(), 'Пак (измислено)');
                $this->fail('Очакваше се грешка.');
            } catch (ValidationException $e) {
                $this->assertSame(['reason'], array_keys($e->errors()));
            }
        }
        $this->assertSame(2, ManualOperation::query()->count());
        $this->assertTrue($operation->fresh()->isReversed());
    }

    public function test_operation_is_not_an_accrual_for_the_issued_month(): void
    {
        $this->operation(['account' => '418'] + $this->lease($this->first), ['account' => 'income'], ['operated_on' => '20.12.2026']);

        $this->assertSame([], app(Reconciliation::class)->differences('2026-12'));
        $this->assertContains('manual_operation', LedgerKind::notAccrual());
    }

    public function test_operations_are_append_only(): void
    {
        $operation = $this->operation(['account' => 'fund', 'fund_id' => $this->fund->id], ['account' => 'income']);

        $this->expectException(\LogicException::class);
        $operation->forceFill(['reason' => 'Х'])->save();
    }

    public function test_journal_has_the_operation_and_the_reversal(): void
    {
        $operation = $this->operation(['account' => 'fund', 'fund_id' => $this->fund->id], ['account' => 'income']);
        $this->service()->reverse($operation, 'Грешка (измислено)');

        $logs = AuditLog::query()->where('auditable_type', 'manual_operations')->orderBy('id')->get();
        $this->assertSame(['created', 'reversed'], $logs->pluck('event')->all());
        $this->assertSame($this->user->id, (int) $logs[0]->user_id);
        $this->assertSame(['old' => null, 'new' => '120.50'], $logs[0]->changes['amount']);
        $this->assertSame(['old' => null, 'new' => 'Приключване на фонда (измислено)'], $logs[0]->changes['reason']);
        $this->assertSame(['old' => null, 'new' => 'Грешка (измислено)'], $logs[1]->changes['reason']);
    }

    public function test_company_b_cannot_use_company_a_records(): void
    {
        auth()->logout(); // новият запис получава фирмата на влезлия: първо изход
        $admin = $this->staff(['is_company_admin' => true], $this->otherCompany);
        $this->actingAs($admin);

        $valid = ['operated_on' => '08.01.2027', 'amount' => '10', 'reason' => 'Измислено', 'credit' => ['account' => 'income']];
        $this->assertSame(['debit.fund_id'], $this->errors(['debit' => ['account' => 'fund', 'fund_id' => $this->fund->id]] + $valid));
        $this->assertSame(['debit.lease_contract_id'], $this->errors(['debit' => ['account' => '418', 'lease_contract_id' => $this->lease->id, 'property_id' => $this->first->id]] + $valid));
        $this->assertSame(['debit.owner_contract_id'], $this->errors(['debit' => ['account' => '408', 'owner_contract_id' => $this->management->id, 'property_id' => $this->first->id]] + $valid));
        $this->assertSame(['debit.utility_account_id'], $this->errors(['debit' => ['account' => '407', 'utility_account_id' => $this->meter->id]] + $valid));

        // Операцията на фирма А не се вижда от фирма Б.
        auth()->logout();
        $this->actingAs($this->user);
        $this->operation(['account' => 'fund', 'fund_id' => $this->fund->id], ['account' => 'income']);
        auth()->logout();
        $this->actingAs($admin);
        $this->assertSame(0, ManualOperation::query()->count());
        $this->assertSame(0, LedgerEntry::query()->where('kind', 'manual_operation')->count());
    }
}
