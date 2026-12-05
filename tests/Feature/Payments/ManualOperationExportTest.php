<?php

namespace Tests\Feature\Payments;

use App\Enums\OwnerContractType;
use App\Enums\PaymentMethod;
use App\Models\ExportBatch;
use App\Models\ExportBatchEntry;
use App\Models\Fund;
use App\Models\FundProperty;
use App\Models\LeaseContract;
use App\Models\LedgerEntry;
use App\Models\ManualOperation;
use App\Models\Owner;
use App\Models\OwnerContract;
use App\Models\Property;
use App\Models\Provider;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Services\Charges\Issuer;
use App\Services\Charges\MonthWorksheet;
use App\Services\Export\ExportBatches;
use App\Services\Export\ExportSettings;
use App\Services\Export\MicroinvestRows;
use App\Services\LeaseContractService;
use App\Services\OwnerContractService;
use App\Services\Payments\ManualOperationService;
use App\Services\Utilities\UtilityAccountService;
use Carbon\CarbonImmutable;
use Tests\Feature\Screens\ScreenTestCase;

/**
 * Ръчна операция (PROJECT.md, т. 8, 05.12.2026), стъпка 4: експортът.
 *
 * - четири нови сметки в „Настройки за експорта“: каса, банка, приход
 *   (излишъци) и разход (липси); задължителни само ако има операция за
 *   експорт, която ги ползва;
 * - операция с отметка „влиза в експорта“ е един ред „дебит – кредит“ с
 *   аналитиките (418/договор/имот, 491/договор/имот, 408/договор/имот,
 *   407/вид/имот, фонд/номер, сметките от настройките), основание
 *   „Ръчна операция“, документ — номерът на операцията; сторното е същият ред
 *   с минус; без отметката не влиза в пакет;
 * - операцията по 408 не променя реда за прихода на управителя;
 * - сверката на пакета брои и ръчните операции.
 *
 * Пример: договор за управление „Представител, %“ (10 %) за № 901 и № 902;
 * договор за наем за № 901 (300) и № 902 (200) от 01.12.2026; декември е
 * издаден. Фонд с № 901, абонат за ток 0066666 само на № 902. „Днес“ е
 * 10.01.2027. Само измислени данни и номера на сметки.
 */
class ManualOperationExportTest extends ScreenTestCase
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
        $this->first = $this->record(Property::class, ['number' => 901]);
        $this->second = $this->record(Property::class, ['number' => 902]);
        $owner = $this->record(Owner::class, ['name' => 'Мира Измислена']);
        $tenant = $this->record(Tenant::class, ['name' => 'Тодор Измислен']);
        $this->actingAs($this->user);

        $this->management = app(OwnerContractService::class)->create(['type' => OwnerContractType::RepresentativePercent, 'owner_id' => $owner->id,
            'signed_on' => '2026-01-01', 'commission_percent' => '10', 'payment_method' => PaymentMethod::Cash,
            'lines' => [['property_id' => $this->first->id], ['property_id' => $this->second->id]]]);
        $this->lease = app(LeaseContractService::class)->create(['tenant_id' => $tenant->id, 'signed_on' => '2026-12-01', 'lines' => [
            ['property_id' => $this->first->id, 'rent' => '300'],
            ['property_id' => $this->second->id, 'rent' => '200'],
        ]]);
        app(MonthWorksheet::class)->generate('2026-12');
        app(Issuer::class)->issueMonth('2026-12');

        $this->fund = Fund::query()->create(['name' => 'Вход Измислен']);
        FundProperty::query()->create(['fund_id' => $this->fund->id, 'property_id' => $this->first->id]);
        $provider = Provider::query()->create(['name' => 'Ток Измислен']);
        $this->meter = app(UtilityAccountService::class)->create(['provider_id' => $provider->id, 'number' => '0066666', 'kind' => 'electricity',
            'billing' => 'actual', 'valid_from' => '2026-12-01', 'properties' => [['property_id' => $this->second->id]]]);
    }

    private function settings(array $override = []): void
    {
        app(ExportSettings::class)->save($override + [
            'tenant' => '418', 'deposit' => '491', 'owner' => '408', 'utility' => '407', 'fund' => '406',
            'revenue_representative_percent' => '703/1', 'revenue_representative_fixed' => '703/2', 'revenue_sublease_individual' => '703/3',
            'revenue_sublease_legal' => '703/4', 'revenue_own' => '417/1', 'revenue_penalty' => '703/9', 'revenue_other' => '709',
            'manager_cost' => '609/2', 'kind_electricity' => '1',
            'manual_cash' => '501', 'manual_bank' => '503/1', 'manual_income' => '799/1', 'manual_expense' => '699/1',
        ]);
    }

    private function operation(array $debit, array $credit, string $amount, ?bool $inExport = true, string $date = '20.12.2026'): ManualOperation
    {
        return app(ManualOperationService::class)->record(['operated_on' => $date, 'amount' => $amount, 'reason' => 'Измислено основание',
            'debit' => $debit, 'credit' => $credit, 'in_export' => $inExport === null ? null : ($inExport ? '1' : '0')]);
    }

    private function tenantSide(Property $property): array
    {
        return ['account' => '418', 'lease_contract_id' => $this->lease->id, 'property_id' => $property->id];
    }

    private function batch(string $month): ExportBatch
    {
        return app(ExportBatches::class)->create(CarbonImmutable::parse($month.'-01'));
    }

    /** Редовете на пакета: [сума, дебит, кредит, основание, документ]. */
    private function rows(ExportBatch $batch, bool $manualOnly = true): array
    {
        $built = app(MicroinvestRows::class)->build($batch);
        $this->assertTrue($built['ok'], 'Сверката не е наред: '.json_encode($built['check']));

        return array_values(array_map(fn ($r) => [$r['cents'], $r['debit'], $r['credit'], $r['basis'], $r['document']],
            array_filter($built['rows'], fn ($r) => ! $manualOnly || $r['basis'] === 'Ръчна операция')));
    }

    public function test_four_new_accounts_in_the_settings_required_only_when_used(): void
    {
        foreach (['manual_cash', 'manual_bank', 'manual_income', 'manual_expense'] as $key) {
            $this->assertSame('account', ExportSettings::keys()[$key] ?? null, $key);
            $this->assertNotSame('export.settings.keys.'.$key, __('export.settings.keys.'.$key));
        }
        $this->settings(['manual_cash' => '', 'manual_bank' => '', 'manual_income' => '', 'manual_expense' => '']);
        $this->assertSame([], array_values(array_filter(app(ExportSettings::class)->missing(), fn ($k) => str_starts_with($k, 'manual_'))));

        // Операция за експорт срещу приход: тогава е нужна само тази сметка; без експорт — не е нужна.
        $this->operation(['account' => 'fund', 'fund_id' => $this->fund->id], ['account' => 'income'], '10');
        $this->operation(['account' => 'cash'], $this->tenantSide($this->first), '5', false);
        $this->assertSame(['manual_income'], array_values(array_filter(app(ExportSettings::class)->missing(), fn ($k) => str_starts_with($k, 'manual_'))));

        $this->get('/company/export')->assertOk()->assertSee(__('export.settings.keys.manual_cash'))->assertSee(__('export.settings.keys.manual_expense'));
    }

    public function test_one_row_per_operation_with_the_analytics(): void
    {
        $this->settings();
        $l = $this->lease->number;
        $m = $this->management->number;
        $f = $this->fund->number;
        $this->operation($this->tenantSide($this->first), ['account' => 'income'], '30');                                         // № 1
        $this->operation(['account' => 'fund', 'fund_id' => $this->fund->id],
            ['account' => '407', 'utility_account_id' => $this->meter->id], '12');                                                     // № 2
        $this->operation(['account' => '491', 'lease_contract_id' => $this->lease->id, 'property_id' => $this->second->id],
            $this->tenantSide($this->second), '50');                                                                                  // № 3
        $this->operation(['account' => '408', 'owner_contract_id' => $this->management->id, 'property_id' => $this->first->id],
            ['account' => 'bank'], '20', true);                                                                                       // № 4
        $this->operation(['account' => 'cash'], $this->tenantSide($this->first), '15', true);                                    // № 5
        $this->operation(['account' => 'expense'], ['account' => '408', 'owner_contract_id' => $this->management->id,
            'property_id' => $this->second->id], '7');                                                                                // № 6

        $batch = $this->batch('2026-12');
        $this->assertSame([
            [3000, "418/$l/901", '799/1', 'Ръчна операция', '1'],
            [1200, "406/$f", '407/1/902', 'Ръчна операция', '2'],
            [5000, "491/$l/902", "418/$l/902", 'Ръчна операция', '3'],
            [2000, "408/$m/901", '503/1', 'Ръчна операция', '4'],
            [1500, '501', "418/$l/901", 'Ръчна операция', '5'],
            [700, '699/1', "408/$m/902", 'Ръчна операция', '6'],
        ], $this->rows($batch));

        // Операциите по 408 не пипат прихода на управителя: 10 % от наема.
        $all = $this->rows($batch, false);
        $this->assertContains([3000, "408/$m/901", '703/1', 'Наем', ''], array_map(fn ($r) => [$r[0], $r[1], $r[2], $r[3], ''], $all));
        $this->assertContains([2000, "408/$m/902", '703/1', 'Наем', ''], array_map(fn ($r) => [$r[0], $r[1], $r[2], $r[3], ''], $all));

        // Всеки запис от книгата е в пакета (двете страни на операцията).
        $manualEntries = LedgerEntry::query()->where('kind', 'manual_operation')->pluck('id');
        $this->assertCount(8, $manualEntries);
        $this->assertSame(8, ExportBatchEntry::query()->whereIn('ledger_entry_id', $manualEntries)->count());
    }

    public function test_without_the_flag_the_operation_stays_out_of_the_batch(): void
    {
        $this->settings();
        $out = $this->operation(['account' => 'cash'], $this->tenantSide($this->first), '15', null); // с каса: по подразбиране не
        $this->assertFalse($out->in_export);
        $this->operation(['account' => 'fund', 'fund_id' => $this->fund->id], ['account' => 'income'], '10', false);

        $this->assertSame([], $this->rows($this->batch('2026-12')));
        $this->assertSame(0, ExportBatchEntry::query()->whereIn('ledger_entry_id', LedgerEntry::query()->where('kind', 'manual_operation')->select('id'))->count());
        // И не чака експорт.
        $this->assertSame(0, app(ExportBatches::class)->pending(CarbonImmutable::parse('2026-12-01'))->where('kind', 'manual_operation')->count());
    }

    public function test_reversal_is_the_same_row_with_minus_in_the_next_batch(): void
    {
        $this->settings();
        $l = $this->lease->number;
        $operation = $this->operation($this->tenantSide($this->first), ['account' => 'income'], '30');
        $this->assertSame([[3000, "418/$l/901", '799/1', 'Ръчна операция', '1']], $this->rows($this->batch('2026-12')));

        // Сторното е с днешна дата (януари): влиза в пакета за януари, след като януари е издаден.
        $reversal = app(ManualOperationService::class)->reverse($operation, 'Грешка (измислено)');
        app(MonthWorksheet::class)->generate('2027-01');
        app(Issuer::class)->issueMonth('2027-01');
        $this->assertSame([[-3000, "418/$l/901", '799/1', 'Ръчна операция', (string) $reversal->number]], $this->rows($this->batch('2027-01')));
    }

    public function test_operation_and_reversal_in_one_batch_cancel_out(): void
    {
        $this->settings();
        $l = $this->lease->number;
        $operation = $this->operation(['account' => 'fund', 'fund_id' => $this->fund->id], $this->tenantSide($this->second), '25', true, '08.01.2027');
        app(ManualOperationService::class)->reverse($operation, 'Грешка (измислено)');
        app(MonthWorksheet::class)->generate('2027-01');
        app(Issuer::class)->issueMonth('2027-01');

        $f = $this->fund->number;
        $this->assertSame([
            [2500, "406/$f", "418/$l/902", 'Ръчна операция', '1'],
            [-2500, "406/$f", "418/$l/902", 'Ръчна операция', '2'],
        ], $this->rows($this->batch('2027-01')));
    }

    public function test_the_check_counts_the_manual_entries(): void
    {
        $this->settings();
        $this->operation($this->tenantSide($this->first), ['account' => 'income'], '30');
        $built = app(MicroinvestRows::class)->build($this->batch('2026-12'));
        $check = collect($built['check'])->keyBy('account');
        // 418 в книгата за декември: наем 500 + операцията 30.
        $this->assertSame([53000, 53000], [$check['418']['ledger'], $check['418']['file']]);
        $this->assertTrue($built['ok']);
    }
}
