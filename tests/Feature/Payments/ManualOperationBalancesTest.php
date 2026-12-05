<?php

namespace Tests\Feature\Payments;

use App\Enums\ChargeType;
use App\Enums\OwnerContractType;
use App\Enums\PaymentMethod;
use App\Enums\Role;
use App\Models\Fund;
use App\Models\FundProperty;
use App\Models\LeaseContract;
use App\Models\LedgerEntry;
use App\Models\ManualOperation;
use App\Models\Owner;
use App\Models\OwnerContract;
use App\Models\PaidUtilityBill;
use App\Models\Property;
use App\Models\Provider;
use App\Models\Statement;
use App\Models\StatementLine;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Services\Charges\Issuer;
use App\Services\Charges\MonthWorksheet;
use App\Services\Dossiers\Dossier;
use App\Services\LeaseContractService;
use App\Services\OwnerContractService;
use App\Services\Payments\Allocation;
use App\Services\Payments\ManualOperationService;
use App\Services\Payments\OwnerAllocation;
use App\Services\Payments\PaymentService;
use App\Services\Reports\Reports;
use App\Services\Utilities\FundLedger;
use App\Services\Utilities\UnallocatedUtilities;
use App\Services\Utilities\UtilityAccountService;
use App\Services\Utilities\UtilityBalances;
use App\Services\Utilities\UtilityImporter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Screens\ScreenTestCase;
use Tests\Support\UtilityFiles;

/**
 * Ръчна операция (PROJECT.md, т. 8, 05.12.2026), стъпка 2: салдата, справките
 * и порталът я отчитат.
 *
 * - 418: кредитът (намалява дълга) се брои като плащане — покрива най-стария
 *   дълг; дебитът е нов дълг без известие. И двете излизат в следващото
 *   известие на договора като отделен ред „Ръчна операция № N: основание“ (само
 *   веднъж, без нов запис в книгата); сторнирана двойка, която още не е
 *   показана, не излиза.
 * - 408: влиза в „За изплащане“ за месеца на датата и в портала на собственика.
 * - фондът: отделен ред „ръчни операции“ в справката, остатъкът ги включва.
 * - 407 на абонат: салдото на имота; с платена сметка — и „Неразпределени“.
 * - 491: държаният депозит, но не и „начисленият“.
 * - порталът показва основанието при 418, 408 и 491, без сторнираните.
 *
 * Пример: договор за управление „Представител, %“ (10 %) на Петя за № 701 и
 * № 702; договор за наем на Борис за № 701 (300) и № 702 (200) от 01.12.2026.
 * Декември е издаден. Фонд „Вход“ с № 701, абонат за ток 0077777 на № 702.
 * „Днес“ е 10.01.2027. Само измислени данни.
 */
class ManualOperationBalancesTest extends ScreenTestCase
{
    use UtilityFiles;

    private User $user;

    private Property $first;

    private Property $second;

    private Owner $owner;

    private Tenant $tenant;

    private LeaseContract $lease;

    private OwnerContract $management;

    private Fund $fund;

    private UtilityAccount $meter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-01-10 12:00:00'));
        $this->user = $this->staff(['is_company_admin' => true]);
        $this->first = $this->record(Property::class, ['number' => 701]);
        $this->second = $this->record(Property::class, ['number' => 702]);
        $this->owner = $this->record(Owner::class, ['name' => 'Петя Измислена']);
        $this->tenant = $this->record(Tenant::class, ['name' => 'Борис Измислен']);
        $this->actingAs($this->user);

        $this->management = app(OwnerContractService::class)->create(['type' => OwnerContractType::RepresentativePercent, 'owner_id' => $this->owner->id,
            'signed_on' => '2026-01-01', 'commission_percent' => '10', 'payment_method' => PaymentMethod::Cash,
            'lines' => [['property_id' => $this->first->id], ['property_id' => $this->second->id]]]);
        $this->lease = app(LeaseContractService::class)->create(['tenant_id' => $this->tenant->id, 'signed_on' => '2026-12-01', 'lines' => [
            ['property_id' => $this->first->id, 'rent' => '300'],
            ['property_id' => $this->second->id, 'rent' => '200'],
        ]]);
        app(MonthWorksheet::class)->generate('2026-12');
        app(Issuer::class)->issueMonth('2026-12');

        $this->fund = Fund::query()->create(['name' => 'Вход (измислен)']);
        FundProperty::query()->create(['fund_id' => $this->fund->id, 'property_id' => $this->first->id]);
        $provider = Provider::query()->create(['name' => 'Ток Измислен', 'easypay_name' => 'IZM EL']);
        $this->meter = app(UtilityAccountService::class)->create(['provider_id' => $provider->id, 'number' => '0077777', 'kind' => 'electricity',
            'billing' => 'actual', 'valid_from' => '2026-12-01', 'properties' => [['property_id' => $this->second->id]]]);
    }

    private function operation(array $debit, array $credit, string $amount, string $reason, string $date = '08.01.2027'): ManualOperation
    {
        return app(ManualOperationService::class)->record(['operated_on' => $date, 'amount' => $amount, 'reason' => $reason,
            'debit' => $debit, 'credit' => $credit]);
    }

    private function tenantSide(Property $property): array
    {
        return ['account' => '418', 'lease_contract_id' => $this->lease->id, 'property_id' => $property->id];
    }

    private function ownerSide(Property $property): array
    {
        return ['account' => '408', 'owner_contract_id' => $this->management->id, 'property_id' => $property->id];
    }

    private function issue(string $month): Statement
    {
        app(MonthWorksheet::class)->generate($month);
        app(Issuer::class)->issueMonth($month);

        return Statement::query()->where('lease_contract_id', $this->lease->id)->whereDate('month', $month.'-01')->sole();
    }

    /** Редовете „ръчна операция“ на известието: [бележка, сума]. */
    private function manualLines(Statement $statement): array
    {
        return StatementLine::query()->where('statement_id', $statement->id)->whereNotNull('ledger_entry_id')->orderBy('id')->get()
            ->map(fn (StatementLine $line) => [$line->note, (string) $line->amount])->all();
    }

    private function client(): User
    {
        auth()->logout();
        $user = User::factory()->create(['company_id' => $this->company->id, 'role' => Role::Client, 'email' => 'klient@example.test',
            'access_level' => 'read', 'property_scope' => 'assigned', 'invitation_accepted_at' => now()]);
        DB::table('portal_links')->insert(['company_id' => $this->company->id, 'user_id' => $user->id, 'tenant_id' => $this->tenant->id]);
        DB::table('portal_links')->insert(['company_id' => $this->company->id, 'user_id' => $user->id, 'owner_id' => $this->owner->id]);

        return $user;
    }

    // --- 418 ---

    public function test_418_credit_pays_the_oldest_debt_like_a_payment_and_debit_is_a_new_debt(): void
    {
        $this->operation(['account' => 'cash'], $this->tenantSide($this->second), '50', 'Отстъпка (измислено)');
        $this->operation($this->tenantSide($this->second), ['account' => 'income'], '30', 'Ключ (измислено)');

        $state = app(Allocation::class)->forLease($this->company->id, $this->lease->id);
        $debts = array_map(fn ($d) => [$d['month'], $d['type'], $d['property_id'], $d['amount'], $d['paid'], $d['statement_id'] === null], $state['debts']);
        // Декември: наем № 701 (300) получава 50 от кредита (най-старият); новият дълг 30 е за януари, без известие.
        $this->assertSame([
            ['2026-12-01', 'rent', $this->first->id, 30000, 5000, false],
            ['2026-12-01', 'rent', $this->second->id, 20000, 0, false],
            ['2027-01-01', 'other', $this->second->id, 3000, 0, true],
        ], $debts);
        $this->assertSame(0, $state['available']);
        $this->assertSame('480.00', app(Dossier::class)->leaseOwes($this->lease));
    }

    public function test_next_statement_shows_each_operation_once_as_its_own_line(): void
    {
        $this->operation($this->tenantSide($this->second), ['account' => 'income'], '30', 'Ключ (измислено)');
        $this->operation(['account' => 'cash'], $this->tenantSide($this->first), '50', 'Отстъпка (измислено)');
        $entries = LedgerEntry::query()->count();

        $january = $this->issue('2027-01');
        $this->assertSame([['Ръчна операция № 1: Ключ (измислено)', '30.00'], ['Ръчна операция № 2: Отстъпка (измислено)', '-50.00']],
            $this->manualLines($january));
        $this->assertSame('480.00', (string) $january->total);
        $this->assertSame(ChargeType::Other, StatementLine::query()->where('statement_id', $january->id)->whereNotNull('ledger_entry_id')->first()->type);
        // Редовете не са нов запис в книгата: само наемът за януари (2) и 408 (2).
        $this->assertSame($entries + 4, LedgerEntry::query()->count());

        // Платено по известие: кредитът намалява и сумата, и платеното.
        app(PaymentService::class)->record($this->lease, ['amount' => '980', 'paid_on' => '10.01.2027', 'method' => 'cash']);
        $paid = app(Allocation::class)->byStatement($this->company->id, [$january]);
        $this->assertSame(['amount' => 48000, 'paid' => 48000], $paid[$january->id]);

        // Следващото известие не ги повтаря.
        $this->travelTo(CarbonImmutable::parse('2027-02-10 12:00:00'));
        $this->assertSame([], $this->manualLines($this->issue('2027-02')));

        // Документът на известието показва реда.
        $this->get("/statements/{$january->id}")->assertOk()->assertSee('Ръчна операция № 1: Ключ (измислено)');
    }

    public function test_a_minus_line_pays_its_own_statement_first_not_the_oldest_debt(): void
    {
        // Декември (500) не е платен. Кредитът 50 излиза като ред с минус в януарското известие.
        $this->operation(['account' => 'cash'], $this->tenantSide($this->first), '50', 'Отстъпка (измислено)');
        $january = $this->issue('2027-01');
        $december = Statement::query()->where('lease_contract_id', $this->lease->id)->whereDate('month', '2026-12-01')->sole();

        $state = app(Allocation::class)->forLease($this->company->id, $this->lease->id);
        $paid = array_map(fn ($d) => [$d['month'], $d['property_id'], $d['paid']], $state['debts']);
        $this->assertSame([
            ['2026-12-01', $this->first->id, 0], ['2026-12-01', $this->second->id, 0],
            ['2027-01-01', $this->first->id, 5000], ['2027-01-01', $this->second->id, 0],
        ], $paid);
        $this->assertSame(0, $state['available']);

        $byStatement = app(Allocation::class)->byStatement($this->company->id, [$december, $january]);
        $this->assertSame(['amount' => 50000, 'paid' => 0], $byStatement[$december->id]);
        $this->assertSame(['amount' => 45000, 'paid' => 0], $byStatement[$january->id]);
    }

    public function test_a_reversal_is_shown_in_the_next_statement_and_an_unshown_pair_is_skipped(): void
    {
        $shown = $this->operation($this->tenantSide($this->second), ['account' => 'income'], '30', 'Ключ (измислено)');
        $pair = $this->operation($this->tenantSide($this->first), ['account' => 'income'], '20', 'Грешка (измислено)');
        app(ManualOperationService::class)->reverse($pair, 'Не е трябвало (измислено)');
        $this->assertSame([['Ръчна операция № 1: Ключ (измислено)', '30.00']], $this->manualLines($this->issue('2027-01')));

        $this->travelTo(CarbonImmutable::parse('2027-02-10 12:00:00'));
        app(ManualOperationService::class)->reverse($shown, 'Върнат ключ (измислено)');
        $this->assertSame([['Сторно на ръчна операция № 1: Върнат ключ (измислено)', '-30.00']], $this->manualLines($this->issue('2027-02')));
    }

    // --- 408 ---

    public function test_408_operations_count_in_to_pay_out_and_in_the_owner_portal(): void
    {
        $this->operation(['account' => 'expense'], $this->ownerSide($this->first), '40', 'Ремонт за сметка на фирмата (измислено)');
        $this->operation($this->ownerSide($this->second), ['account' => 'income'], '15', 'Такса (измислено)');

        $report = app(Reports::class)->payouts(CarbonImmutable::parse('2027-01-01'));
        $this->assertSame(['25.00'], array_column($report['groups'], 'total'));

        // Дебит по 408 срещу приход е корекция: намалява начисленото, не е изплащане.
        $state = app(OwnerAllocation::class)->forContract($this->company->id, $this->management->id);
        $this->assertSame([45000 + 2500, 0], [$state['accrued'], $state['paid_out']]);

        $this->actingAs($this->client())->get("/portal/owners/{$this->owner->id}")->assertOk()
            ->assertSee('Ремонт за сметка на фирмата (измислено)')->assertSee('Такса (измислено)');
    }

    /** Дебит по 408 срещу каса или банка е изплащане (уточнено 05.12.2026): „Изплатено“, порталът и разнасянето. */
    public function test_408_debit_against_cash_or_bank_is_a_payout(): void
    {
        $cash = $this->operation($this->ownerSide($this->first), ['account' => 'cash'], '100', 'Изплатено в брой (измислено)', '20.12.2026');
        $this->operation($this->ownerSide($this->second), ['account' => 'bank'], '30', 'Изплатено по банка (измислено)', '20.12.2026');

        $state = app(OwnerAllocation::class)->forContract($this->company->id, $this->management->id);
        $this->assertSame([45000, 13000], [$state['accrued'], $state['paid_out']]);
        // Най-старият месец първи: декември, № 701 (270) получава 130.
        $this->assertSame([[$this->first->id, 27000, 13000], [$this->second->id, 18000, 0]],
            array_map(fn ($d) => [$d['property_id'], $d['amount'], $d['paid']], $state['debts']));

        $row = app(Reports::class)->payouts(CarbonImmutable::parse('2026-12-01'))['groups'][0];
        $this->assertSame(['450.00', '130.00', '320.00'], [$row['total'], $row['rows'][0]['paid'], $row['rows'][0]['left']]);

        $months = app(\App\Services\Portal\OwnerPortal::class)->months($this->management);
        $this->assertSame([['450.00', '130.00', '320.00']], array_map(fn ($m) => [$m['accrued'], $m['paid'], $m['left']], $months['months']));
        $this->assertSame(['450.00', '130.00', '320.00'], [$months['accrued'], $months['paid'], $months['left']]);

        // Сторното връща изплатеното.
        app(ManualOperationService::class)->reverse($cash, 'Не е изплатено (измислено)');
        $state = app(OwnerAllocation::class)->forContract($this->company->id, $this->management->id);
        $this->assertSame([45000, 3000], [$state['accrued'], $state['paid_out']]);
    }

    // --- фонд ---

    public function test_fund_report_shows_manual_operations_separately_and_the_card_lists_them(): void
    {
        $this->operation(['account' => 'cash'], ['account' => 'fund', 'fund_id' => $this->fund->id], '100', 'Внесено в брой (измислено)');
        $this->operation(['account' => 'fund', 'fund_id' => $this->fund->id], ['account' => 'income'], '40', 'Остатък (измислено)');

        $report = app(FundLedger::class)->report($this->fund);
        $this->assertSame(['0.00', '0.00', '60.00', '60.00'], [$report->collected, $report->paid, $report->manual, $report->left]);

        $this->get("/funds/{$this->fund->id}")->assertOk()->assertSee('ръчна операция № 1')->assertSee('Внесено в брой (измислено)');
    }

    // --- 407 ---

    public function test_407_operation_counts_in_the_property_balance_and_with_a_bill_in_unallocated(): void
    {
        app(UtilityImporter::class)->import($this->easypayFile([
            ['ref' => 770101, 'date' => '2027-01-05 10:00:00', 'number' => 77777, 'provider' => 'IZM EL', 'amount' => 42.00],
        ]), 'jan.xlsx');
        $bill = PaidUtilityBill::query()->sole();
        $balance = fn () => app(UtilityBalances::class)->byProperty($this->company->id)[$this->second->id] ?? null;
        $items = fn () => array_merge(...array_values(app(UnallocatedUtilities::class)->items()));
        $this->assertSame('42.00', $balance());
        $this->assertCount(1, $items());

        // Без сметка: салдото на имота, но не и неразпределените.
        $this->operation(['account' => 'expense'], ['account' => '407', 'utility_account_id' => $this->meter->id], '2', 'Закръгляне (измислено)');
        $this->assertSame('40.00', $balance());
        $this->assertSame('42.00', $items()[0]->left);

        // Със сметката: неразпределеното се затваря.
        $this->operation(['account' => 'expense'], ['account' => '407', 'utility_account_id' => $this->meter->id, 'paid_utility_bill_id' => $bill->id],
            '42', 'Отписана сметка (измислено)');
        $this->assertSame('-2.00', $balance());
        $this->assertSame([], $items());
    }

    public function test_407_bill_must_belong_to_the_account(): void
    {
        $other = app(UtilityAccountService::class)->create(['provider_id' => $this->meter->provider_id, 'number' => '0055555', 'kind' => 'electricity',
            'billing' => 'actual', 'valid_from' => '2026-12-01', 'properties' => [['property_id' => $this->first->id]]]);
        app(UtilityImporter::class)->import($this->easypayFile([
            ['ref' => 550101, 'date' => '2027-01-05 10:00:00', 'number' => 55555, 'provider' => 'IZM EL', 'amount' => 10.00],
        ]), 'jan.xlsx');
        $bill = PaidUtilityBill::query()->where('utility_account_id', $other->id)->sole();

        try {
            $this->operation(['account' => 'expense'], ['account' => '407', 'utility_account_id' => $this->meter->id, 'paid_utility_bill_id' => $bill->id], '10', 'Х');
            $this->fail('Очакваше се грешка.');
        } catch (ValidationException $e) {
            $this->assertSame(['credit.paid_utility_bill_id'], array_keys($e->errors()));
        }
    }

    // --- 491 ---

    public function test_deposit_operation_changes_the_held_deposit_but_not_the_charged_one(): void
    {
        $this->operation(['account' => 'cash'], ['account' => '491', 'lease_contract_id' => $this->lease->id, 'property_id' => $this->first->id],
            '200', 'Депозит, внесен в брой преди системата (измислено)');

        $leases = LeaseContract::query()->with('lines')->whereKey($this->lease->id)->get();
        $this->assertSame('0.00', app(Dossier::class)->tenantDeposits($leases)[$this->lease->id]['charged']);
        $this->assertSame(20000, array_sum(app(\App\Services\Payments\DepositClosingService::class)->held($this->lease)));
    }

    // --- портал и карти ---

    public function test_tenant_portal_shows_the_reason_of_418_and_491_operations_without_the_reversed(): void
    {
        $this->operation($this->tenantSide($this->second), ['account' => 'income'], '30', 'Ключ (измислено)');
        $this->operation(['account' => 'cash'], ['account' => '491', 'lease_contract_id' => $this->lease->id, 'property_id' => $this->first->id],
            '200', 'Депозит в брой (измислено)');
        $reversed = $this->operation($this->tenantSide($this->first), ['account' => 'income'], '20', 'Сгрешена сума (измислено)');
        app(ManualOperationService::class)->reverse($reversed, 'Грешка (измислено)');

        $this->actingAs($this->client())->get("/portal/tenants/{$this->tenant->id}")->assertOk()
            ->assertSee(__('portal.manual.title'))
            ->assertSee('Ключ (измислено)')->assertSee('Депозит в брой (измислено)')
            ->assertDontSee('Сгрешена сума (измислено)')->assertDontSee('Грешка (измислено)')
            ->assertSee('530,00'); // дължи: 500 + 30
    }

    public function test_cards_label_the_entries_with_the_operation_number(): void
    {
        $this->operation($this->tenantSide($this->first), $this->ownerSide($this->first), '12', 'Прехвърляне (измислено)');

        $this->get("/lease-contracts/{$this->lease->id}")->assertOk()->assertSee('ръчна операция № 1')->assertSee('Прехвърляне (измислено)');
        $this->get("/owner-contracts/{$this->management->id}")->assertOk()->assertSee('ръчна операция № 1');
    }
}
