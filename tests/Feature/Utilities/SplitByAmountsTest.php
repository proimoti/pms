<?php

namespace Tests\Feature\Utilities;

use App\Enums\LedgerKind;
use App\Models\ChargeDraft;
use App\Models\LedgerEntry;
use App\Models\PaidUtilityBill;
use App\Models\PaidUtilityBillPart;
use App\Models\Property;
use App\Models\Provider;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Services\Charges\Issuer;
use App\Services\Charges\MonthWorksheet;
use App\Services\Export\ExportBatches;
use App\Services\Utilities\AmountSplits;
use App\Services\Utilities\UnallocatedUtilities;
use App\Services\Utilities\UtilityAccountService;
use App\Services\Utilities\UtilityBalances;
use App\Services\Utilities\UtilityCalculator;
use App\Services\Utilities\UtilityDecisions;
use App\Services\Utilities\UtilityImporter;
use App\Services\Utilities\UtilityMovements;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Contracts\ContractTestCase;
use Tests\Support\Funds;
use Tests\Support\UtilityFiles;

/**
 * Общ абонат „по суми“ (решено 08.12.2026), стъпка 2: абонатът и вносът.
 *
 * - начин на разпределение „по съотношение“ (досега) или „по суми“; „по суми“
 *   е само за реален абонат, не „от фонд“, с поне два имота; имотите са без
 *   проценти; смяната е по всяко време, важи за внесените след нея, но не и
 *   докато има сметка, която чака разбивка;
 * - сметката на абонат „по суми“ не се дели при вноса: записва се по 407 към
 *   абоната, без имот, и „чака разбивка“ (секция най-горе в „Неразпределени“ и
 *   ред на Началото); не дава редове в месеца; записът за разбивката не се
 *   експортира (в Микроинвест общият абонат е една аналитика);
 * - „Преразпредели по суми“ за сметка, разделена по проценти преди смяната:
 *   обратни записи на старите дялове и сметката чака разбивка; не може, ако
 *   дял е в издадено известие (ясно съобщение) или има решение или ръчна
 *   операция по сметката; редовете ѝ в неиздадена работна таблица отпадат.
 *
 * Пример: газ на № A, № B и № C. Само измислени номера, имена и суми.
 */
class SplitByAmountsTest extends ContractTestCase
{
    use Funds, UtilityFiles;

    private Provider $gasProvider;

    private Property $a;

    private Property $b;

    private Property $c;

    private int $ref = 880000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->staff->forceFill(self::twoFactor())->save();
        $this->travelTo(CarbonImmutable::parse('2026-12-06 09:00:00'));
        $this->gasProvider = Provider::query()->create(['name' => 'Газ Измислен', 'easypay_name' => 'IZM GAZ']);
        $this->a = $this->property();
        $this->b = $this->property();
        $this->c = $this->property();
        $this->percentContract([$this->a, $this->b, $this->c]);
    }

    private static function twoFactor(): array
    {
        $raw = User::factory()->withTwoFactor(app(Google2FA::class)->generateSecretKey())->raw(['company_id' => null]);

        return array_intersect_key($raw, array_flip(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at']));
    }

    private function data(array $extra = []): array
    {
        return array_merge([
            'provider_id' => $this->gasProvider->id, 'number' => '0066601', 'kind' => 'gas', 'billing' => 'actual', 'valid_from' => '2026-01-01',
            'split_method' => 'amounts',
            'properties' => [['property_id' => $this->a->id], ['property_id' => $this->b->id], ['property_id' => $this->c->id]],
        ], $extra);
    }

    private function amounts(array $extra = []): UtilityAccount
    {
        return app(UtilityAccountService::class)->create($this->data($extra));
    }

    /** Абонат „по съотношение“ за № A (60%) и № B (40%). */
    private function ratio(): UtilityAccount
    {
        return app(UtilityAccountService::class)->create($this->data(['split_method' => 'ratio',
            'properties' => [['property_id' => $this->a->id, 'share' => '60'], ['property_id' => $this->b->id, 'share' => '40']]]));
    }

    private function bill(UtilityAccount $account, string $paidAt, float $amount): PaidUtilityBill
    {
        $this->ref++;
        app(UtilityImporter::class)->import($this->easypayFile([
            ['ref' => $this->ref, 'date' => "{$paidAt} 10:00:00", 'number' => (int) $account->number, 'provider' => 'IZM GAZ', 'amount' => $amount],
        ]), 'f.xlsx');

        return PaidUtilityBill::query()->where('reference', (string) $this->ref)->sole();
    }

    private function update(UtilityAccount $account, array $extra): UtilityAccount
    {
        $data = $this->data($extra + ['split_method' => $account->split_method->value]);
        if (! isset($extra['properties']) && $account->split_method->value === 'ratio') {
            $data['properties'] = $account->properties->map(fn ($l) => ['property_id' => $l->property_id, 'share' => $l->share])->all();
        }

        return app(UtilityAccountService::class)->update($account->fresh(), $data);
    }

    private function splits(): AmountSplits
    {
        return app(AmountSplits::class);
    }

    /** Записите по 407 на сметката: [вид, имот, сума]. */
    private function entries(PaidUtilityBill $bill): array
    {
        return LedgerEntry::query()->withoutGlobalScopes()->where('paid_utility_bill_id', $bill->id)->where('account', '407')->orderBy('id')->get()
            ->map(fn (LedgerEntry $e) => [$e->kind->value, $e->property_id === null ? null : (int) $e->property_id, (string) $e->amount])->all();
    }

    private function lease(Property $property, string $from = '2026-11-01')
    {
        return $this->leaseContract([], ['signed_on' => $from, 'lines' => [['property_id' => $property->id, 'rent' => '500.00']]]);
    }

    private function message(callable $action): string
    {
        try {
            $action();
        } catch (ValidationException $e) {
            return implode(' ', $e->errors()['bill'] ?? array_merge(...array_values($e->errors())));
        }
        $this->fail('Очаквах отказ.');
    }

    // Абонатът

    public function test_amounts_subscriber_is_saved_without_shares(): void
    {
        $account = $this->amounts(['properties' => [['property_id' => $this->a->id, 'share' => '50'], ['property_id' => $this->b->id, 'share' => '50']]]);

        $this->assertSame('amounts', $account->split_method->value);
        $this->assertSame([null, null], $account->properties->pluck('share')->all());
    }

    public function test_ratio_is_the_default(): void
    {
        $data = $this->data(['properties' => [['property_id' => $this->a->id, 'share' => '60'], ['property_id' => $this->b->id, 'share' => '40']]]);
        unset($data['split_method']);

        $this->assertSame('ratio', app(UtilityAccountService::class)->create($data)->split_method->value);
    }

    public function test_amounts_only_for_actual_subscriber_not_from_fund_with_two_properties(): void
    {
        $fund = $this->fund([$this->a, $this->b, $this->c]);

        $this->assertRejected(fn () => $this->amounts(['billing' => 'fixed', 'fixed_amount' => '10', 'fund_id' => $fund->id]), 'split_method');
        $this->assertRejected(fn () => $this->amounts(['paid_from_fund' => '1', 'fund_id' => $fund->id]), 'split_method');
        $this->assertRejected(fn () => $this->amounts(['properties' => [['property_id' => $this->a->id]]]), 'split_method');
        $this->assertSame(0, UtilityAccount::query()->count());
    }

    public function test_method_changes_any_time_but_not_while_a_bill_waits(): void
    {
        $account = $this->ratio();
        $old = $this->bill($account, '2026-12-05', 100.00);

        $account = $this->update($account, ['split_method' => 'amounts',
            'properties' => [['property_id' => $this->a->id], ['property_id' => $this->b->id]]]);
        $this->assertSame('amounts', $account->split_method->value);
        $this->assertCount(2, $old->fresh()->parts, 'внесената преди смяната остава разделена');

        $this->bill($account, '2026-12-06', 50.00);
        $this->assertRejected(fn () => $this->update($account, ['split_method' => 'ratio',
            'properties' => [['property_id' => $this->a->id, 'share' => '60'], ['property_id' => $this->b->id, 'share' => '40']]]), 'split_method');
        $this->assertSame('amounts', $account->fresh()->split_method->value);
    }

    // Вносът

    public function test_bill_of_amounts_subscriber_waits_for_a_breakdown(): void
    {
        $account = $this->amounts();
        $bill = $this->bill($account, '2026-12-05', 1234.56);

        $this->assertTrue($bill->isAwaitingSplit());
        $this->assertCount(0, $bill->parts);
        $this->assertSame([['utility_paid', null, '1234.56']], $this->entries($bill));
        $this->assertSame([], app(UtilityBalances::class)->byProperty($this->staff->company_id));
        $this->assertSame([$bill->id], $this->splits()->awaiting()->pluck('id')->all());
    }

    /** Записите по 407 без имот и без фонд (само такава сметка може да „чака разбивка“). */
    private function withoutProperty(): int
    {
        return LedgerEntry::query()->withoutGlobalScopes()->where('account', '407')->whereNull('property_id')->whereNull('fund_id')->count();
    }

    public function test_ratio_subscriber_never_books_407_without_a_property(): void
    {
        $account = $this->ratio();
        $this->lease($this->a); // № B е празен: сметката иска решение
        $issued = $this->bill($account, '2026-11-20', 100.00);
        app(MonthWorksheet::class)->generate('2026-11');
        app(Issuer::class)->issueMonth('2026-11');
        $bill = $this->bill($account, '2026-12-05', 50.00);
        $this->bill($account, '2026-12-06', 0.01); // дял с остатък от закръгляне
        app(MonthWorksheet::class)->generate('2026-12');

        $decision = app(UtilityDecisions::class)->toManager($bill, $this->b->id, 'празен');
        app(UtilityDecisions::class)->cancel($decision, 'грешно');
        app(UtilityDecisions::class)->toNextTenant($bill, $this->b->id, $this->lease($this->b, '2026-12-01'), 'новият наемател');
        $this->assertRejected(fn () => $this->splits()->resplit($issued->fresh()), 'bill');
        $this->staff->forceFill(['is_company_admin' => true])->save(); // ръчна операция прави администраторът
        $this->assertRejected(fn () => app(\App\Services\Payments\ManualOperationService::class)->record(['operated_on' => '08.12.2026', 'amount' => '5.00',
            'reason' => 'опит без имот', 'debit' => ['account' => '407', 'utility_account_id' => $account->id, 'paid_utility_bill_id' => $bill->id],
            'credit' => ['account' => 'bank']]), 'debit.property_id');
        app(MonthWorksheet::class)->generate('2026-12');
        app(Issuer::class)->issueMonth('2026-12');

        $this->assertGreaterThan(0, LedgerEntry::query()->withoutGlobalScopes()->where('account', '407')->count());
        $this->assertSame(0, $this->withoutProperty());
        $this->assertSame([], $this->splits()->awaiting()->all());
    }

    public function test_awaiting_shows_any_amount_without_a_property_and_marks_a_wrong_subscriber(): void
    {
        $good = $this->bill($this->amounts(['number' => '0066602']), '2026-12-04', 80.00);
        $account = $this->ratio();
        $wrong = $this->bill($account, '2026-12-05', 100.00);
        // Грешка в кода (измислена): запис без имот при абонат „по съотношение“.
        \App\Services\Charges\Ledger::book(CarbonImmutable::parse('2026-12-01'), LedgerKind::UtilityPaid, [
            'account' => \App\Enums\LedgerAccount::Utility, 'type' => \App\Enums\ChargeType::Utility, 'paid_utility_bill_id' => $wrong->id,
        ], 1234);

        $this->assertSame([$good->id, $wrong->id], $this->splits()->awaiting()->pluck('id')->all());
        $rows = $this->splits()->awaitingRows();
        $this->assertSame([[$good->id, '80.00', false], [$wrong->id, '12.34', true]],
            array_map(fn ($r) => [$r['bill']->id, $r['amount'], $r['wrong']], $rows));

        $html = $this->get('/utility-unallocated')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<tr class="row-error">(?:(?!</tr>).)*'.preg_quote($wrong->reference, '#').'(?:(?!</tr>).)*12,34(?:(?!</tr>).)*'
            .preg_quote('Грешка: абонатът не е „по суми“ – съобщете', '#').'(?:(?!</tr>).)*</tr>#su', $html);
        $this->assertMatchesRegularExpression('#<tr>(?:(?!</tr>).)*'.preg_quote($good->reference, '#').'(?:(?!</tr>).)*</tr>#su', $html);
        $this->assertSame(1, substr_count($html, 'Грешка: абонатът не е „по суми“'));

        $this->assertMatchesRegularExpression('#href="/utility-unallocated\#awaiting-split"><span>Сметки, които чакат разбивка</span><span class="count">2</span>#u',
            $this->get('/dashboard')->assertOk()->getContent());
    }

    public function test_import_preview_does_not_split_an_amounts_bill(): void
    {
        $account = $this->amounts();
        $preview = app(UtilityImporter::class)->preview($this->easypayFile([
            ['ref' => 1, 'date' => '2026-12-05 10:00:00', 'number' => (int) $account->number, 'provider' => 'IZM GAZ', 'amount' => 90],
        ]));

        $this->assertCount(1, $preview->bills);
        $this->assertSame([], $preview->bills[0]->parts);
    }

    public function test_ratio_bill_is_not_waiting(): void
    {
        $bill = $this->bill($this->ratio(), '2026-12-05', 100.00);

        $this->assertFalse($bill->isAwaitingSplit());
        $this->assertSame([], $this->splits()->awaiting()->all());
    }

    public function test_waiting_bill_gives_no_rows_in_the_month_and_is_not_in_the_other_lists(): void
    {
        $this->lease($this->a);
        $bill = $this->bill($this->amounts(), '2026-12-05', 300.00);

        app(MonthWorksheet::class)->generate('2026-12');

        $this->assertSame(0, ChargeDraft::query()->where('paid_utility_bill_id', $bill->id)->count());
        $this->assertSame(['decide' => [], 'waiting' => []], app(UnallocatedUtilities::class)->items());
    }

    public function test_movements_show_the_waiting_amount_in_the_total(): void
    {
        $account = $this->amounts();
        $this->bill($account, '2026-12-05', 300.00);

        $movements = app(UtilityMovements::class)->for($account);
        $this->assertSame('300.00', $movements['awaiting']);
        $this->assertSame('300.00', $movements['total']);
    }

    // „Преразпредели по суми“

    public function test_resplit_reverses_the_old_shares_and_the_bill_waits(): void
    {
        $account = $this->ratio();
        $bill = $this->bill($account, '2026-12-05', 100.00);
        $this->update($account, ['split_method' => 'amounts', 'properties' => [['property_id' => $this->a->id], ['property_id' => $this->b->id]]]);

        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00'));
        $this->splits()->resplit($bill->fresh());

        $this->assertSame([
            ['utility_paid', $this->a->id, '60.00'], ['utility_paid', $this->b->id, '40.00'],
            ['utility_split', $this->a->id, '-60.00'], ['utility_split', $this->b->id, '-40.00'], ['utility_split', null, '100.00'],
        ], $this->entries($bill));
        $this->assertSame('2026-12-01', LedgerEntry::query()->where('kind', 'utility_split')->first()->month->toDateString());
        $this->assertTrue($bill->fresh()->isAwaitingSplit());
        $this->assertSame(2, PaidUtilityBillPart::query()->where('paid_utility_bill_id', $bill->id)->count(), 'старите дялове се пазят (само добавяне)');
        $this->assertSame([], app(UtilityCalculator::class)->forBill($bill->fresh(), CarbonImmutable::parse('2026-12-01')), 'месецът не я дели');
        $this->assertSame([$this->a->id => '0.00', $this->b->id => '0.00'], app(UtilityBalances::class)->byProperty($this->staff->company_id));
        $this->assertSame([$bill->id], $this->splits()->awaiting()->pluck('id')->all());
    }

    public function test_resplit_drops_the_bill_from_an_unissued_worksheet(): void
    {
        $account = $this->ratio();
        $this->lease($this->a);
        $bill = $this->bill($account, '2026-12-05', 100.00);
        app(MonthWorksheet::class)->generate('2026-12');
        $this->assertSame(1, ChargeDraft::query()->where('paid_utility_bill_id', $bill->id)->count());

        $this->update($account, ['split_method' => 'amounts', 'properties' => [['property_id' => $this->a->id], ['property_id' => $this->b->id]]]);
        $this->splits()->resplit($bill->fresh());

        $this->assertSame(0, ChargeDraft::query()->where('paid_utility_bill_id', $bill->id)->count());
        app(MonthWorksheet::class)->generate('2026-12');
        $this->assertSame(0, ChargeDraft::query()->where('paid_utility_bill_id', $bill->id)->count());
    }

    public function test_resplit_is_refused_when_a_share_is_in_an_issued_statement(): void
    {
        $account = $this->ratio();
        $this->lease($this->a);
        $bill = $this->bill($account, '2026-12-05', 100.00);
        app(MonthWorksheet::class)->generate('2026-12');
        app(Issuer::class)->issueMonth('2026-12');
        $this->update($account, ['split_method' => 'amounts', 'properties' => [['property_id' => $this->a->id], ['property_id' => $this->b->id]]]);
        $before = $this->entries($bill);

        $message = $this->message(fn () => $this->splits()->resplit($bill->fresh()));

        $this->assertStringContainsString('издадено известие', $message);
        $this->assertSame($before, $this->entries($bill));
        $this->assertFalse($bill->fresh()->isAwaitingSplit());
        $this->assertSame($message, $this->splits()->blocker($bill->fresh()));
    }

    public function test_resplit_is_refused_while_a_decision_is_active(): void
    {
        $account = $this->ratio();
        $bill = $this->bill($account, '2026-12-05', 100.00); // и двата имота са празни
        $decision = app(UtilityDecisions::class)->toManager($bill, $this->b->id, 'празен');
        $this->update($account, ['split_method' => 'amounts', 'properties' => [['property_id' => $this->a->id], ['property_id' => $this->b->id]]]);

        $this->assertStringContainsString('решение', $this->message(fn () => $this->splits()->resplit($bill->fresh())));

        app(UtilityDecisions::class)->cancel($decision, 'ще се разбие по суми');
        $this->assertNull($this->splits()->blocker($bill->fresh()));
        $this->splits()->resplit($bill->fresh());
        $this->assertTrue($bill->fresh()->isAwaitingSplit());
    }

    public function test_resplit_is_refused_for_ratio_subscriber_and_for_a_waiting_bill(): void
    {
        $account = $this->ratio();
        $bill = $this->bill($account, '2026-12-05', 100.00);
        $this->assertStringContainsString('по суми', $this->message(fn () => $this->splits()->resplit($bill)));

        $waiting = $this->bill($this->amounts(['number' => '0066602']), '2026-12-05', 80.00);
        $this->assertSame(__('utilities.resplit.waiting'), $this->message(fn () => $this->splits()->resplit($waiting)));
        $this->assertSame([['utility_paid', null, '80.00']], $this->entries($waiting));
    }

    public function test_only_staff_who_decide_can_resplit(): void
    {
        $account = $this->ratio();
        $bill = $this->bill($account, '2026-12-05', 100.00);
        $this->update($account, ['split_method' => 'amounts', 'properties' => [['property_id' => $this->a->id], ['property_id' => $this->b->id]]]);
        $before = $this->entries($bill);

        // Служител без право да решава: отказът е на „Преразпредели“ (ясен текст), а не на книгата.
        foreach ([User::factory()->readOnly(), User::factory()->assignedPropertiesOnly()] as $factory) {
            $this->actingAs($factory->create(['company_id' => $this->staff->company_id]));
            try {
                $this->splits()->resplit($bill->fresh());
                $this->fail('Очаквах отказ.');
            } catch (AuthorizationException $e) {
                $this->assertSame(__('utilities.resplit.forbidden'), $e->getMessage());
            }
        }

        $this->assertSame($before, $this->entries($bill));
        $this->assertFalse($bill->fresh()->isAwaitingSplit());
    }

    public function test_staff_who_cannot_decide_see_no_button_and_get_a_normal_refusal(): void
    {
        $account = $this->ratio();
        $bill = $this->bill($account, '2026-12-05', 100.00);
        $account = $this->update($account, ['split_method' => 'amounts', 'properties' => [['property_id' => $this->a->id], ['property_id' => $this->b->id]]]);
        $reader = User::factory()->readOnly()->create(['company_id' => $this->staff->company_id]);
        $reader->forceFill(self::twoFactor())->save();
        $this->actingAs($reader);

        $html = $this->get("/utility-accounts/{$account->id}")->assertOk()->getContent();
        $this->assertStringNotContainsString('/resplit"', $html);
        $this->assertStringNotContainsString('>'.__('utilities.resplit.button').'</button>', $html);
        $this->assertStringContainsString($bill->reference, $html, 'сметката се вижда, само бутонът липсва');

        $this->post("/utility-bills/{$bill->id}/resplit")->assertForbidden()
            ->assertSee(__('charges.messages.cannot_manage'))->assertDontSee('SQLSTATE');
        $this->assertSame(0, LedgerEntry::query()->withoutGlobalScopes()->where('kind', 'utility_split')->count());
        $this->assertFalse($bill->fresh()->isAwaitingSplit());
    }

    public function test_export_does_not_take_the_breakdown_entries(): void
    {
        $account = $this->ratio();
        $bill = $this->bill($account, '2026-12-05', 100.00);
        $this->update($account, ['split_method' => 'amounts', 'properties' => [['property_id' => $this->a->id], ['property_id' => $this->b->id]]]);
        $this->splits()->resplit($bill->fresh());

        $kinds = app(ExportBatches::class)->pending(CarbonImmutable::parse('2026-12-01'))->pluck('kind')->map(fn ($k) => $k->value)->unique()->values()->all();
        $this->assertSame(['utility_paid'], $kinds);
    }

    // Екраните

    public function test_unallocated_shows_waiting_bills_first(): void
    {
        $bill = $this->bill($this->amounts(), '2026-12-05', 1234.56);

        $html = $this->get('/utility-unallocated')->assertOk()->getContent();

        $this->assertStringContainsString('id="awaiting-split"', $html);
        $this->assertLessThan(strpos($html, __('utilities.unallocated.decide')), strpos($html, 'Чакат разбивка'));
        $this->assertStringContainsString('1 234,56', $html);
        $this->assertStringContainsString($bill->reference, $html);
        $this->assertStringContainsString('№ 0066601', $html);
    }

    public function test_unallocated_says_when_nothing_waits(): void
    {
        $this->get('/utility-unallocated')->assertOk()->assertSee('Чакат разбивка')->assertSee('Няма сметки, които чакат разбивка.');
    }

    public function test_home_shows_a_row_for_waiting_bills(): void
    {
        $this->get('/dashboard')->assertOk()->assertDontSee('/utility-unallocated#awaiting-split', false);

        $this->bill($this->amounts(), '2026-12-05', 300.00);
        $this->bill($this->amounts(['number' => '0066602']), '2026-12-05', 200.00);

        $html = $this->get('/dashboard')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<a class="home-row" href="/utility-unallocated\#awaiting-split"><span>Сметки, които чакат разбивка</span><span class="count">2</span></a>#u', $html);
    }

    public function test_form_offers_the_split_method(): void
    {
        $html = $this->get('/utility-accounts/create')->assertOk()->getContent();

        $this->assertStringContainsString('name="split_method"', $html);
        $this->assertStringContainsString('По съотношение', $html);
        $this->assertStringContainsString('По суми', $html);
    }

    public function test_card_shows_the_method_and_bills_to_resplit(): void
    {
        $account = $this->ratio();
        $this->lease($this->a);
        $issued = $this->bill($account, '2026-12-05', 100.00);
        app(MonthWorksheet::class)->generate('2026-12');
        app(Issuer::class)->issueMonth('2026-12');
        $free = $this->bill($account, '2026-12-06', 70.00);
        $account = $this->update($account, ['split_method' => 'amounts', 'properties' => [['property_id' => $this->a->id], ['property_id' => $this->b->id]]]);

        $html = $this->get("/utility-accounts/{$account->id}")->assertOk()->getContent();

        $this->assertStringContainsString('По суми', $html);
        $this->assertStringContainsString('action="/utility-bills/'.$free->id.'/resplit"', $html);
        $this->assertStringNotContainsString('action="/utility-bills/'.$issued->id.'/resplit"', $html);
        $this->assertStringContainsString($this->splits()->blocker($issued->fresh()), $html);
    }

    public function test_resplit_button_works_and_refusal_is_shown(): void
    {
        $account = $this->ratio();
        $bill = $this->bill($account, '2026-12-05', 100.00);
        $account = $this->update($account, ['split_method' => 'amounts', 'properties' => [['property_id' => $this->a->id], ['property_id' => $this->b->id]]]);

        $this->post("/utility-bills/{$bill->id}/resplit")->assertRedirect("/utility-accounts/{$account->id}")->assertSessionHas('status');
        $this->assertTrue($bill->fresh()->isAwaitingSplit());

        $this->post("/utility-bills/{$bill->id}/resplit")->assertRedirect()->assertSessionHasErrors('bill');
    }

    // Фирми

    public function test_company_a_does_not_see_or_resplit_bills_of_company_b(): void
    {
        $foreign = $this->inOtherCompany(function () {
            $provider = Provider::query()->create(['name' => 'Друг Газ', 'easypay_name' => 'DRUG GAZ']);
            [$x, $y] = [$this->property(), $this->property()];
            app(UtilityAccountService::class)->create([
                'provider_id' => $provider->id, 'number' => '999', 'kind' => 'gas', 'billing' => 'actual', 'valid_from' => '2026-01-01',
                'split_method' => 'amounts', 'properties' => [['property_id' => $x->id], ['property_id' => $y->id]],
            ]);
            app(UtilityImporter::class)->import($this->easypayFile([
                ['ref' => 1, 'date' => '2026-12-05 10:00:00', 'number' => 999, 'provider' => 'DRUG GAZ', 'amount' => 70],
            ]), 'f.xlsx');

            return PaidUtilityBill::query()->sole();
        });

        $this->assertSame([], $this->splits()->awaiting()->all());
        $this->assertSame(__('utilities.resplit.not_found'), $this->message(fn () => $this->splits()->resplit($foreign)));
        $this->post("/utility-bills/{$foreign->id}/resplit")->assertNotFound();
        $this->assertSame(0, LedgerEntry::query()->withoutGlobalScopes()->where('kind', 'utility_split')->count());
    }
}
