<?php

namespace Tests\Feature\Utilities;

use App\Models\ChargeDraft;
use App\Models\LedgerEntry;
use App\Models\ManualOperation;
use App\Models\PaidUtilityBill;
use App\Models\Property;
use App\Models\Provider;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Models\UtilityImportIssue;
use App\Services\Charges\Issuer;
use App\Services\Charges\MonthWorksheet;
use App\Services\Export\ExportBatches;
use App\Services\Export\ExportSettings;
use App\Services\Export\MicroinvestRows;
use App\Services\Payments\ManualOperationService;
use App\Services\Utilities\AmountSplits;
use App\Services\Utilities\FundLedger;
use App\Services\Utilities\PaidBillCancellations;
use App\Services\Utilities\UnallocatedUtilities;
use App\Services\Utilities\UtilityAccountService;
use App\Services\Utilities\UtilityBalances;
use App\Services\Utilities\UtilityCalculator;
use App\Services\Utilities\UtilityMonth;
use App\Services\Utilities\UtilityDecisions;
use App\Services\Utilities\UtilityImporter;
use App\Services\Utilities\UtilityMovements;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Contracts\ContractTestCase;
use Tests\Support\Funds;
use Tests\Support\UtilityFiles;

/**
 * „Отмени внесената сметка“ (решено 10.12.2026, PROJECT.md, т. 5.3).
 *
 * - само администраторът на фирмата, с причина;
 * - обратни записи по 407 (или по фонда) с вид „отменена сметка“, в месеца на
 *   плащане; нищо не се трие; редовете в неиздадена таблица отпадат;
 * - отказ при издадено известие, разбивка по суми, решение, ръчна операция;
 * - експортирана сметка: позволено, с предупреждение; обратните записи
 *   излизат в следващия пакет като сторно (същият ред с минус);
 * - сметката остава в историята като „Отменена“, а номерът на превода се
 *   освобождава за нов внос; докато не е отменена, вторият внос е забранен.
 *
 * Само измислени номера, имена и суми.
 */
class CancelPaidBillTest extends ContractTestCase
{
    use Funds, UtilityFiles;

    private Property $a;

    private Property $b;

    private UtilityAccount $amounts;

    private UtilityAccount $ratio;

    private int $ref = 880000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->staff->forceFill(['is_company_admin' => true] + self::twoFactor())->save();
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00:00'));
        Provider::query()->create(['name' => 'Газ Измислен', 'easypay_name' => 'IZM GAZ']);
        [$this->a, $this->b] = [$this->property(), $this->property()];
        $this->percentContract([$this->a, $this->b]);
        $this->amounts = $this->subscriber('0066601', 'amounts');
        $this->ratio = $this->subscriber('0066602', 'ratio');
    }

    private static function twoFactor(): array
    {
        $raw = User::factory()->withTwoFactor(app(Google2FA::class)->generateSecretKey())->raw(['company_id' => null]);

        return array_intersect_key($raw, array_flip(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at']));
    }

    private function subscriber(string $number, string $method, array $extra = []): UtilityAccount
    {
        $lines = $method === 'amounts'
            ? [['property_id' => $this->a->id], ['property_id' => $this->b->id]]
            : [['property_id' => $this->a->id, 'share' => '50'], ['property_id' => $this->b->id, 'share' => '50']];

        return app(UtilityAccountService::class)->create($extra + [
            'provider_id' => Provider::query()->value('id'), 'number' => $number, 'kind' => 'gas', 'billing' => 'actual', 'valid_from' => '2026-01-01',
            'split_method' => $method, 'properties' => $lines,
        ]);
    }

    private function file(int $ref, UtilityAccount|string $account, float $amount, string $paidAt = '2026-12-05'): string
    {
        $number = $account instanceof UtilityAccount ? (int) $account->number : $account;

        return $this->easypayFile([['ref' => $ref, 'date' => "{$paidAt} 10:00:00", 'number' => $number, 'provider' => 'IZM GAZ', 'amount' => $amount]]);
    }

    private function bill(UtilityAccount $account, float $amount, ?int $ref = null, string $paidAt = '2026-12-05'): PaidUtilityBill
    {
        $ref ??= ++$this->ref;
        app(UtilityImporter::class)->import($this->file($ref, $account, $amount, $paidAt), 'f.xlsx');

        return PaidUtilityBill::query()->where('reference', (string) $ref)->latest('id')->firstOrFail();
    }

    private function service(): PaidBillCancellations
    {
        return app(PaidBillCancellations::class);
    }

    private function cancel(PaidUtilityBill $bill, ?string $reason = 'грешна сума във файла (измислено)'): void
    {
        $this->service()->cancel($bill->fresh(), $reason);
    }

    /** Записите на сметката: [вид, имот, фонд, сума]. */
    private function entries(PaidUtilityBill $bill): array
    {
        return LedgerEntry::query()->withoutGlobalScopes()->where('paid_utility_bill_id', $bill->id)->orderBy('id')->get()
            ->map(fn (LedgerEntry $e) => [$e->kind->value, $e->property_id === null ? null : (int) $e->property_id,
                $e->fund_id === null ? null : (int) $e->fund_id, (string) $e->amount])->all();
    }

    private function refusal(callable $action, string $key = 'bill'): string
    {
        try {
            $action();
        } catch (ValidationException $e) {
            return $e->errors()[$key][0];
        }
        $this->fail('Очаквах отказ.');
    }

    private function exportSettings(): void
    {
        app(ExportSettings::class)->save([
            'tenant' => '418', 'deposit' => '491', 'owner' => '408', 'utility' => '407', 'fund' => '406',
            'revenue_representative_percent' => '703/1', 'revenue_representative_fixed' => '703/2', 'revenue_sublease_individual' => '703/3',
            'revenue_sublease_legal' => '703/4', 'revenue_own' => '417/1', 'revenue_penalty' => '703/9', 'revenue_other' => '709',
            'manager_cost' => '609/2', 'include_paid_bills' => '1', 'bank_epay' => '503/2', 'bank_easypay' => '503/3', 'kind_gas' => '3', 'kind_common' => '9',
        ]);
    }

    // Отмяната

    public function test_cancel_reverses_a_waiting_bill_and_frees_the_transfer_number(): void
    {
        $bill = $this->bill($this->amounts, 100.00);

        $this->cancel($bill);

        $this->assertSame([['utility_paid', null, null, '100.00'], ['utility_cancel', null, null, '-100.00']], $this->entries($bill));
        $reversal = LedgerEntry::query()->where('kind', 'utility_cancel')->sole();
        $this->assertSame('2026-12-01', $reversal->month->toDateString(), 'в месеца на плащане');
        $this->assertSame('грешна сума във файла (измислено)', $reversal->reason);
        $this->assertFalse($bill->fresh()->isAwaitingSplit());
        $this->assertSame([], app(AmountSplits::class)->awaiting()->all());
        $this->assertTrue($bill->fresh()->isCancelled());
        $this->assertSame([$this->staff->id, 'грешна сума във файла (измислено)'],
            [(int) $bill->fresh()->cancellation->cancelled_by, $bill->fresh()->cancellation->reason]);

        // Същият номер на превода се внася отново, с правилната сума.
        $this->assertSame([], app(UtilityImporter::class)->preview($this->file($this->ref, $this->amounts, 90.00))->duplicates);
        $again = $this->bill($this->amounts, 90.00, $this->ref);
        $this->assertNotSame($bill->id, $again->id);
        $this->assertSame(2, PaidUtilityBill::query()->where('reference', (string) $this->ref)->count(), 'старата остава в историята');
        $this->assertSame([$again->id], app(AmountSplits::class)->awaiting()->pluck('id')->all());
        $this->assertSame('90.00', app(UtilityMovements::class)->for($this->amounts)['awaiting']);
    }

    public function test_the_same_number_is_refused_while_the_bill_is_not_cancelled(): void
    {
        $bill = $this->bill($this->amounts, 100.00);

        $this->assertCount(1, app(UtilityImporter::class)->preview($this->file($this->ref, $this->amounts, 90.00))->duplicates);
        app(UtilityImporter::class)->import($this->file($this->ref, $this->amounts, 90.00), 'f.xlsx');
        $this->assertSame(1, PaidUtilityBill::query()->where('reference', (string) $this->ref)->count());

        // И в базата.
        $this->expectException(QueryException::class);
        PaidUtilityBill::query()->create($bill->only(['import_batch_id', 'utility_account_id', 'source', 'reference', 'paid_at', 'amount']));
    }

    public function test_ratio_bill_reverses_each_part_and_leaves_the_worksheet(): void
    {
        $this->leaseContract([], ['signed_on' => '2026-11-01', 'lines' => [['property_id' => $this->a->id, 'rent' => '500.00']]]);
        $bill = $this->bill($this->ratio, 80.00);
        app(MonthWorksheet::class)->generate('2026-12');
        $this->assertSame(1, ChargeDraft::query()->where('paid_utility_bill_id', $bill->id)->count());

        $this->cancel($bill);

        $this->assertSame([
            ['utility_paid', $this->a->id, null, '40.00'], ['utility_paid', $this->b->id, null, '40.00'],
            ['utility_cancel', $this->a->id, null, '-40.00'], ['utility_cancel', $this->b->id, null, '-40.00'],
        ], $this->entries($bill));
        $this->assertSame(0, ChargeDraft::query()->where('paid_utility_bill_id', $bill->id)->count(), 'редът в неиздадената таблица отпада');
        $this->assertSame([$this->a->id => '0.00', $this->b->id => '0.00'], app(UtilityBalances::class)->byProperty($this->staff->company_id));
        $this->assertSame(['decide' => [], 'waiting' => []], app(UnallocatedUtilities::class)->items());

        app(MonthWorksheet::class)->generate('2026-12');
        $this->assertSame(0, ChargeDraft::query()->where('paid_utility_bill_id', $bill->id)->count(), 'отменената сметка не влиза в месеца');
        $december = CarbonImmutable::parse('2026-12-01');
        $this->assertFalse(app(UtilityMonth::class)->bills($this->staff->company_id, $december)->contains('id', $bill->id), 'не е сред сметките на месеца');
        $this->assertSame([], app(UtilityCalculator::class)->forBill($bill->fresh(), $december), 'и няма какво да се дели');
    }

    public function test_reversal_is_in_the_month_of_payment(): void
    {
        $bill = $this->bill($this->ratio, 80.00, null, '2026-11-20');

        $this->cancel($bill);

        $this->assertSame(['2026-11-01'], LedgerEntry::query()->where('kind', 'utility_cancel')->get()
            ->map(fn (LedgerEntry $e) => $e->month->toDateString())->unique()->values()->all());
    }

    public function test_cancelled_ratio_bill_is_not_offered_for_resplit_after_the_switch_to_amounts(): void
    {
        $bill = $this->bill($this->ratio, 80.00);
        $this->cancel($bill);

        $switched = app(UtilityAccountService::class)->update($this->ratio->fresh(), [
            'provider_id' => $this->ratio->provider_id, 'number' => $this->ratio->number, 'kind' => 'gas', 'billing' => 'actual', 'valid_from' => '2026-01-01',
            'split_method' => 'amounts', 'properties' => [['property_id' => $this->a->id], ['property_id' => $this->b->id]],
        ]);

        $this->assertSame([], app(AmountSplits::class)->candidates($switched));
    }

    public function test_decision_row_with_the_number_of_a_cancelled_bill_is_imported_on_retry(): void
    {
        $bill = $this->bill($this->amounts, 100.00);
        $this->cancel($bill);
        app(UtilityImporter::class)->import($this->file($this->ref, '0066697', 90.00), 'f.xlsx'); // още непознат абонат
        $this->subscriber('0066697', 'amounts');

        $this->assertSame(1, app(UtilityImporter::class)->retryOpen());
        $this->assertSame(['100.00', '90.00'], PaidUtilityBill::query()->where('reference', (string) $this->ref)->orderBy('id')->pluck('amount')->map(fn ($a) => (string) $a)->all());
    }

    public function test_fund_bill_reverses_the_fund_expense(): void
    {
        $fund = $this->fund([$this->a, $this->b], ['name' => 'Вход (измислен)']);
        $light = $this->subscriber('0066603', 'ratio', ['paid_from_fund' => '1', 'fund_id' => $fund->id,
            'properties' => [['property_id' => $this->a->id], ['property_id' => $this->b->id]]]);
        $bill = $this->bill($light, 25.00);

        $this->cancel($bill);

        $this->assertSame([['fund_expense', null, $fund->id, '25.00'], ['utility_cancel', null, $fund->id, '-25.00']], $this->entries($bill));
        $this->assertSame('0.00', app(FundLedger::class)->report($fund)->paid);
    }

    public function test_bill_imported_from_a_decision_row_frees_the_number_too(): void
    {
        app(UtilityImporter::class)->import($this->file(++$this->ref, '0066699', 70.00), 'f.xlsx'); // непознат номер → за решение
        $issue = UtilityImportIssue::query()->sole();
        $known = $this->subscriber('0066699', 'amounts');
        app(UtilityImporter::class)->retryOpen();
        $bill = PaidUtilityBill::query()->where('reference', (string) $this->ref)->sole();
        $this->assertSame([UtilityImportIssue::IMPORTED, $bill->id], [$issue->fresh()->status, (int) $issue->fresh()->paid_utility_bill_id]);

        $this->cancel($bill);

        // Отново със същия номер: този път за друг (непознат) абонат — става нов ред „за решение“.
        app(UtilityImporter::class)->import($this->file($this->ref, '0066698', 60.00), 'f.xlsx');
        $this->assertSame([UtilityImportIssue::IMPORTED, UtilityImportIssue::OPEN],
            UtilityImportIssue::query()->where('reference', (string) $this->ref)->orderBy('id')->pluck('status')->all());
        app(UtilityImporter::class)->import($this->file($this->ref + 1, $known, 65.00), 'f.xlsx');
        $this->assertSame(['65.00'], app(AmountSplits::class)->awaiting()->map(fn ($b) => (string) $b->amount)->all(), 'отменената не чака');
    }

    // Откази

    public function test_refused_for_a_split_by_amounts_until_the_split_is_cancelled(): void
    {
        $bill = $this->bill($this->amounts, 100.00);
        app(AmountSplits::class)->split($bill->fresh(), [$this->a->id => '30', $this->b->id => '70']);
        $before = $this->entries($bill);

        $this->assertSame(__('utilities.cancel_bill.split'), $this->refusal(fn () => $this->cancel($bill)));
        $this->assertSame($before, $this->entries($bill));

        app(AmountSplits::class)->cancelSplit($bill->fresh());
        $this->cancel($bill);
        $this->assertSame(0, app(AmountSplits::class)->awaitingCents($bill->fresh()));
        $this->assertSame([$this->a->id => '0.00', $this->b->id => '0.00'], app(UtilityBalances::class)->byProperty($this->staff->company_id));
    }

    public function test_refused_while_a_decision_is_active(): void
    {
        $bill = $this->bill($this->ratio, 80.00); // и двата имота са празни
        $decision = app(UtilityDecisions::class)->toManager($bill, $this->b->id, 'празен (измислено)');

        $this->assertSame(__('utilities.resplit.decision'),$this->refusal(fn () => $this->cancel($bill)));

        app(UtilityDecisions::class)->cancel($decision, 'ще се внесе отново');
        $this->cancel($bill);
        $this->assertTrue($bill->fresh()->isCancelled());
    }

    public function test_refused_with_a_manual_operation_on_the_bill(): void
    {
        $bill = $this->bill($this->ratio, 80.00);
        app(ManualOperationService::class)->record([
            'operated_on' => '10.12.2026', 'amount' => '5.00', 'reason' => 'измислена поправка',
            'debit' => ['account' => '407', 'utility_account_id' => $this->ratio->id, 'property_id' => $this->a->id, 'paid_utility_bill_id' => $bill->id],
            'credit' => ['account' => 'income'],
        ]);

        $this->assertSame(__('utilities.resplit.manual'),$this->refusal(fn () => $this->cancel($bill)));
        $this->assertFalse($bill->fresh()->isCancelled());
    }

    public function test_manual_operation_cannot_use_a_cancelled_bill(): void
    {
        $cancelled = $this->bill($this->ratio, 80.00);
        $this->cancel($cancelled);
        $active = $this->bill($this->ratio, 60.00);
        $side = fn (PaidUtilityBill $bill) => ['account' => '407', 'utility_account_id' => $this->ratio->id, 'property_id' => $this->a->id, 'paid_utility_bill_id' => $bill->id];

        // В списъка.
        $this->get('/manual-operations/create?'.http_build_query(['debit' => ['account' => '407', 'utility_account_id' => $this->ratio->id]]))->assertOk()
            ->assertSee('· '.$active->reference.'</option>', false)->assertDontSee('· '.$cancelled->reference.'</option>', false);

        // При директна заявка.
        $record = fn (PaidUtilityBill $bill) => app(ManualOperationService::class)->record([
            'operated_on' => '10.12.2026', 'amount' => '5.00', 'reason' => 'измислена поправка', 'debit' => $side($bill), 'credit' => ['account' => 'income'],
        ]);
        $this->assertSame(__('manual.errors.bill_cancelled'), $this->refusal(fn () => $record($cancelled), 'debit.paid_utility_bill_id'));
        $this->post('/manual-operations', ['operated_on' => '10.12.2026', 'amount' => '5,00', 'reason' => 'опит', 'debit' => $side($cancelled),
            'credit' => ['account' => 'income'], 'confirm' => '1'])->assertSessionHasErrors('debit.paid_utility_bill_id');
        $this->assertSame(0, ManualOperation::query()->count());
        $record($active);
        $this->assertSame(1, ManualOperation::query()->count());
    }

    public function test_refused_when_a_share_is_in_an_issued_statement(): void
    {
        $this->leaseContract([], ['signed_on' => '2026-11-01', 'lines' => [['property_id' => $this->a->id, 'rent' => '500.00']]]);
        $bill = $this->bill($this->ratio, 80.00, null);
        $this->leaseContract([], ['signed_on' => '2026-11-01', 'lines' => [['property_id' => $this->b->id, 'rent' => '400.00']]]);
        app(MonthWorksheet::class)->generate('2026-12');
        app(Issuer::class)->issueMonth('2026-12');
        $before = $this->entries($bill);

        $message = $this->refusal(fn () => $this->cancel($bill));

        $this->assertStringContainsString('издадено известие', $message);
        $this->assertStringContainsString('ръчна корекция', $message);
        $this->assertSame($before, $this->entries($bill));
    }

    public function test_refused_twice_and_for_another_company(): void
    {
        $bill = $this->bill($this->amounts, 100.00);
        $this->cancel($bill);
        $this->assertSame(__('utilities.cancel_bill.already'), $this->refusal(fn () => $this->cancel($bill)));
        $this->assertSame(1, LedgerEntry::query()->where('kind', 'utility_cancel')->count());

        $foreign = $this->inOtherCompany(function () {
            Provider::query()->create(['name' => 'Друг Газ', 'easypay_name' => 'DRUG GAZ']);
            $x = $this->property();
            app(UtilityAccountService::class)->create([
                'provider_id' => Provider::query()->value('id'), 'number' => '999', 'kind' => 'gas', 'billing' => 'actual', 'valid_from' => '2026-01-01',
                'properties' => [['property_id' => $x->id]],
            ]);
            app(UtilityImporter::class)->import($this->easypayFile([
                ['ref' => 1, 'date' => '2026-12-05 10:00:00', 'number' => 999, 'provider' => 'DRUG GAZ', 'amount' => 70],
            ]), 'f.xlsx');

            return PaidUtilityBill::query()->sole();
        });
        $this->assertSame(__('utilities.cancel_bill.not_found'), $this->refusal(fn () => $this->service()->cancel($foreign, 'опит')));
        $this->get("/utility-bills/{$foreign->id}/cancel")->assertNotFound();
        $this->post("/utility-bills/{$foreign->id}/cancel", ['reason' => 'опит'])->assertNotFound();
        $this->assertSame(0, LedgerEntry::query()->withoutGlobalScopes()->where('paid_utility_bill_id', $foreign->id)->where('kind', 'utility_cancel')->count());
    }

    public function test_only_the_company_admin_and_only_with_a_reason(): void
    {
        $bill = $this->bill($this->amounts, 100.00);

        $this->assertSame(__('utilities.cancel_bill.reason_required'), $this->refusal(fn () => $this->cancel($bill, '  '), 'reason'));
        $this->assertSame(__('utilities.cancel_bill.reason_required'), $this->refusal(fn () => $this->cancel($bill, str_repeat('я', 501)), 'reason'));
        $this->cancel($bill->fresh(), str_repeat('я', 500));
        $other = $this->bill($this->amounts, 50.00);

        $this->staff->forceFill(['is_company_admin' => false])->save();
        try {
            $this->cancel($other);
            $this->fail('Очаквах отказ.');
        } catch (AuthorizationException $e) {
            $this->assertSame(__('utilities.cancel_bill.forbidden'), $e->getMessage());
        }
        $this->get("/utility-bills/{$other->id}/cancel")->assertForbidden();
        $this->post("/utility-bills/{$other->id}/cancel", ['reason' => 'опит'])->assertForbidden();
        $this->get("/utility-accounts/{$this->amounts->id}")->assertOk()->assertDontSee("/utility-bills/{$other->id}/cancel");
        $this->assertFalse($other->fresh()->isCancelled());
    }

    // Експорт

    public function test_exported_bill_is_cancelled_with_a_warning_and_the_reversal_goes_to_the_next_export(): void
    {
        $bill = $this->bill($this->amounts, 100.00);
        app(MonthWorksheet::class)->generate('2026-12');
        app(Issuer::class)->issueMonth('2026-12');
        $this->exportSettings();
        $first = app(ExportBatches::class)->create(CarbonImmutable::parse('2026-12-01'));
        $this->assertTrue($this->service()->isExported($bill->fresh()));
        $this->get("/utility-bills/{$bill->id}/cancel")->assertOk()->assertSee(__('utilities.cancel_bill.exported'));

        $this->cancel($bill);
        $this->assertTrue($bill->fresh()->cancellation->was_exported);

        $rows = app(MicroinvestRows::class)->build($first)['rows'];
        $this->assertSame([[10000, '407/0066601', '503/3']], array_map(fn ($r) => [$r['cents'], $r['debit'], $r['credit']], $rows));
        $next = app(ExportBatches::class)->create(CarbonImmutable::parse('2026-12-01'));
        $built = app(MicroinvestRows::class)->build($next);
        $this->assertSame([[-10000, '407/0066601', '503/3', $bill->reference]],
            array_map(fn ($r) => [$r['cents'], $r['debit'], $r['credit'], $r['document']], $built['rows']), 'сторно: същият ред с минус');
        $this->assertTrue($built['ok'], 'сверката е наред');
    }

    public function test_reversal_for_an_already_exported_month_of_payment_waits_for_the_next_batch_of_that_month(): void
    {
        $bill = $this->bill($this->amounts, 100.00, null, '2026-11-20');
        app(MonthWorksheet::class)->generate('2026-11');
        app(Issuer::class)->issueMonth('2026-11');
        $this->exportSettings();
        $november = CarbonImmutable::parse('2026-11-01');
        app(ExportBatches::class)->create($november);
        $pending = fn () => collect(app(ExportBatches::class)->months())->firstWhere(fn ($m) => $m['month']->equalTo($november))['pending'];
        $this->assertSame(0, $pending());

        $this->cancel($bill);

        $this->assertSame(1, $pending(), 'екранът „Експорт“ показва нов запис за ноември');
        $next = app(ExportBatches::class)->create($november);
        $built = app(MicroinvestRows::class)->build($next);
        $this->assertSame([[-10000, '407/0066601', '503/3', $bill->reference]],
            array_map(fn ($r) => [$r['cents'], $r['debit'], $r['credit'], $r['document']], $built['rows']));
        $this->assertTrue($built['ok']);
        $this->assertSame(0, $pending(), 'нищо не остава');
    }

    public function test_bill_that_is_not_exported_has_no_warning(): void
    {
        $bill = $this->bill($this->amounts, 100.00);

        $this->assertFalse($this->service()->isExported($bill));
        $this->get("/utility-bills/{$bill->id}/cancel")->assertOk()->assertDontSee(__('utilities.cancel_bill.exported'));
        $this->cancel($bill);
        $this->assertFalse($bill->fresh()->cancellation->was_exported);
    }

    public function test_bill_cancelled_before_any_export_gives_the_row_and_its_reversal(): void
    {
        $bill = $this->bill($this->amounts, 100.00);
        $this->cancel($bill);
        app(MonthWorksheet::class)->generate('2026-12');
        app(Issuer::class)->issueMonth('2026-12');
        $this->exportSettings();

        $built = app(MicroinvestRows::class)->build(app(ExportBatches::class)->create(CarbonImmutable::parse('2026-12-01')));

        $this->assertSame([[10000, '407/0066601', '503/3'], [-10000, '407/0066601', '503/3']],
            array_map(fn ($r) => [$r['cents'], $r['debit'], $r['credit']], $built['rows']));
        $this->assertTrue($built['ok']);
    }

    // Екраните

    public function test_card_page_and_history_show_the_cancelled_bill(): void
    {
        $bill = $this->bill($this->ratio, 80.00);
        $this->get("/utility-accounts/{$this->ratio->id}")->assertOk()->assertSee("/utility-bills/{$bill->id}/cancel");
        $this->get("/utility-bills/{$bill->id}/cancel")->assertOk()->assertSee(__('utilities.cancel_bill.title'))->assertSee($bill->reference);

        $this->post("/utility-bills/{$bill->id}/cancel", ['reason' => ''])->assertSessionHasErrors('reason');
        $this->assertFalse($bill->fresh()->isCancelled());
        $this->post("/utility-bills/{$bill->id}/cancel", ['reason' => 'грешна сума (измислено)'])
            ->assertRedirect("/utility-accounts/{$this->ratio->id}")->assertSessionHas('status', __('utilities.cancel_bill.done'));

        $this->get("/utility-accounts/{$this->ratio->id}")->assertOk()
            ->assertSee(__('utilities.cancel_bill.cancelled'))->assertSee('грешна сума (измислено)')
            ->assertDontSee("/utility-bills/{$bill->id}/cancel");
        $this->get("/utility-imports/{$bill->import_batch_id}")->assertOk()->assertSee(__('utilities.cancel_bill.cancelled'));
        $rows = collect(app(UtilityMovements::class)->for($this->ratio)['properties'])->firstWhere('property_id', $this->a->id)['rows'];
        $this->assertSame([['paid', '40.00', $bill->reference], ['cancelled', '-40.00', $bill->reference]],
            array_map(fn ($r) => [$r['kind'], $r['amount'], $r['reference']], $rows));
        $this->get("/utility-accounts/{$this->ratio->id}/movements")->assertOk()->assertSee(__('utilities.movements.kinds.cancelled'));
    }

    public function test_refusal_is_shown_on_the_page_without_the_form(): void
    {
        $bill = $this->bill($this->amounts, 100.00);
        app(AmountSplits::class)->split($bill->fresh(), [$this->a->id => '100']);

        $this->get("/utility-bills/{$bill->id}/cancel")->assertOk()->assertSee(__('utilities.cancel_bill.split'))
            ->assertDontSee('>'.__('utilities.cancel_bill.confirm').'</button>', false);
        $this->post("/utility-bills/{$bill->id}/cancel", ['reason' => 'опит'])->assertSessionHasErrors('bill');
        $this->assertFalse($bill->fresh()->isCancelled());
    }

    public function test_other_staff_member_who_is_admin_of_another_company_sees_nothing(): void
    {
        $bill = $this->bill($this->amounts, 100.00);
        $this->actingAs($this->otherStaff);
        $this->otherStaff->forceFill(['is_company_admin' => true] + self::twoFactor())->save();
        $this->assertNotSame($this->staff->company_id, $this->otherStaff->fresh()->company_id);

        $this->get("/utility-bills/{$bill->id}/cancel")->assertNotFound();
        $this->post("/utility-bills/{$bill->id}/cancel", ['reason' => 'опит'])->assertNotFound();
        $this->assertFalse($bill->fresh()->isCancelled());
    }
}
