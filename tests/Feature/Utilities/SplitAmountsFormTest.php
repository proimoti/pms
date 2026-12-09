<?php

namespace Tests\Feature\Utilities;

use App\Enums\ChargeType;
use App\Enums\LedgerAccount;
use App\Enums\LedgerKind;
use App\Models\ChargeDraft;
use App\Models\LedgerEntry;
use App\Models\PaidUtilityBill;
use App\Models\Property;
use App\Models\Provider;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Services\Charges\Issuer;
use App\Services\Charges\Ledger;
use App\Services\Charges\MonthWorksheet;
use App\Services\Utilities\AmountSplits;
use App\Services\Utilities\UnallocatedUtilities;
use App\Services\Utilities\UtilityAccountService;
use App\Services\Utilities\UtilityBalances;
use App\Services\Utilities\UtilityImporter;
use App\Services\Utilities\UtilityMovements;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Contracts\ContractTestCase;
use Tests\Support\UtilityFiles;

/**
 * Общ абонат „по суми“, стъпка 3 (решено 08.12.2026): „Разпредели“.
 *
 * - сметката, която чака разбивка, се разпределя със сума за всеки имот на
 *   абоната; сборът трябва да е точно сумата, която чака; записите са
 *   „разбивка“ по 407: − без имот и + по всеки имот (нулевите не се пишат);
 * - после месецът дели сумата на имота между наемателите по периода на
 *   абоната, както при обикновена сметка;
 * - Excel с колони „№ имот“ (номерът на имота в приложението) и „сума“ само
 *   попълва формата: нищо не се записва;
 * - „Отмени разбивката“: обратни записи и сметката отново чака разбивка; не
 *   може, ако дял е в издадено известие (тогава — ръчна корекция);
 * - червен ред (абонатът не е „по суми“) няма бутон „Разпредели“ и се отказва.
 *
 * Само измислени номера, имена и суми.
 */
class SplitAmountsFormTest extends ContractTestCase
{
    use UtilityFiles;

    private Provider $gasProvider;

    private Property $a;

    private Property $b;

    private Property $c;

    private UtilityAccount $account;

    private int $ref = 770000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->staff->forceFill(self::twoFactor())->save();
        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00'));
        $this->gasProvider = Provider::query()->create(['name' => 'Газ Измислен', 'easypay_name' => 'IZM GAZ']);
        [$this->a, $this->b, $this->c] = [$this->property(), $this->property(), $this->property()];
        $this->percentContract([$this->a, $this->b, $this->c]);
        $this->account = $this->subscriber('0055501', 'amounts');
    }

    private static function twoFactor(): array
    {
        $raw = User::factory()->withTwoFactor(app(Google2FA::class)->generateSecretKey())->raw(['company_id' => null]);

        return array_intersect_key($raw, array_flip(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at']));
    }

    private function subscriber(string $number, string $method): UtilityAccount
    {
        $lines = $method === 'amounts'
            ? [['property_id' => $this->a->id], ['property_id' => $this->b->id], ['property_id' => $this->c->id]]
            : [['property_id' => $this->a->id, 'share' => '50'], ['property_id' => $this->b->id, 'share' => '50']];

        return app(UtilityAccountService::class)->create([
            'provider_id' => $this->gasProvider->id, 'number' => $number, 'kind' => 'gas', 'billing' => 'actual', 'valid_from' => '2026-01-01',
            'split_method' => $method, 'properties' => $lines,
        ]);
    }

    private function bill(string $paidAt, float $amount, ?UtilityAccount $account = null): PaidUtilityBill
    {
        $this->ref++;
        app(UtilityImporter::class)->import($this->easypayFile([
            ['ref' => $this->ref, 'date' => "{$paidAt} 10:00:00", 'number' => (int) ($account ?? $this->account)->number, 'provider' => 'IZM GAZ', 'amount' => $amount],
        ]), 'f.xlsx');

        return PaidUtilityBill::query()->where('reference', (string) $this->ref)->sole();
    }

    private function splits(): AmountSplits
    {
        return app(AmountSplits::class);
    }

    /** @param array<int, string> $byProperty */
    private function split(PaidUtilityBill $bill, array $byProperty): void
    {
        $this->splits()->split($bill->fresh(), $byProperty);
    }

    /** Записите по 407 на сметката: [вид, имот, сума]. */
    private function entries(PaidUtilityBill $bill): array
    {
        return LedgerEntry::query()->withoutGlobalScopes()->where('paid_utility_bill_id', $bill->id)->where('account', '407')->orderBy('id')->get()
            ->map(fn (LedgerEntry $e) => [$e->kind->value, $e->property_id === null ? null : (int) $e->property_id, (string) $e->amount])->all();
    }

    private function errors(callable $action): array
    {
        try {
            $action();
        } catch (ValidationException $e) {
            return $e->errors();
        }
        $this->fail('Очаквах отказ.');
    }

    private function lease(Property $property, string $from = '2026-11-01')
    {
        return $this->leaseContract([], ['signed_on' => $from, 'lines' => [['property_id' => $property->id, 'rent' => '500.00']]]);
    }

    /** Измислен запис без имот при абонат „по съотношение“ (червен ред). */
    private function wrongBill(): PaidUtilityBill
    {
        $bill = $this->bill('2026-12-05', 100.00, $this->subscriber('0055502', 'ratio'));
        Ledger::book(CarbonImmutable::parse('2026-12-01'), LedgerKind::UtilityPaid, [
            'account' => LedgerAccount::Utility, 'type' => ChargeType::Utility, 'paid_utility_bill_id' => $bill->id,
        ], 1234);

        return $bill;
    }

    // Разпределянето

    public function test_split_books_a_share_for_each_property_and_the_bill_stops_waiting(): void
    {
        $bill = $this->bill('2026-12-05', 100.00);

        $this->split($bill, [$this->a->id => '30,00', $this->b->id => '70', $this->c->id => '0']);

        $this->assertSame([
            ['utility_paid', null, '100.00'],
            ['utility_split', null, '-100.00'], ['utility_split', $this->a->id, '30.00'], ['utility_split', $this->b->id, '70.00'],
        ], $this->entries($bill));
        $this->assertSame('2026-12-01', LedgerEntry::query()->where('kind', 'utility_split')->first()->month->toDateString());
        $this->assertFalse($bill->fresh()->isAwaitingSplit());
        $this->assertSame([], $this->splits()->awaiting()->all());
        $this->assertSame([$this->a->id => '30.00', $this->b->id => '70.00'], app(UtilityBalances::class)->byProperty($this->staff->company_id));
    }

    public function test_amounts_accept_bulgarian_format(): void
    {
        $bill = $this->bill('2026-12-05', 1234.56);

        $this->split($bill, [$this->c->id => '', $this->b->id => '0,06', $this->a->id => '1 234,50']);

        $this->assertSame([[null, '-1234.56'], [$this->a->id, '1234.50'], [$this->b->id, '0.06']],
            array_map(fn ($e) => [$e[1], $e[2]], array_slice($this->entries($bill), 1)), 'по реда на имотите в абоната');
        $this->assertSame([$this->a->id => '1234.50', $this->b->id => '0.06'], app(UtilityBalances::class)->byProperty($this->staff->company_id));
    }

    public function test_the_month_divides_each_share_between_tenants_and_empty_property_asks_for_a_decision(): void
    {
        $this->lease($this->a);
        $bill = $this->bill('2026-12-05', 100.00);
        $this->split($bill, [$this->a->id => '30.00', $this->b->id => '70.00']);

        app(MonthWorksheet::class)->generate('2026-12');

        $rows = ChargeDraft::query()->where('paid_utility_bill_id', $bill->id)->get();
        $this->assertSame([[$this->a->id, '30.00']], $rows->map(fn ($r) => [(int) $r->property_id, (string) $r->amount])->all());
        $decide = app(UnallocatedUtilities::class)->items()['decide'];
        $this->assertCount(1, $decide);
        $this->assertSame([$this->b->id, '70.00', '70.00'], [$decide[0]->propertyId, $decide[0]->paid, $decide[0]->left]);
    }

    public function test_total_must_equal_the_waiting_amount_exactly(): void
    {
        $bill = $this->bill('2026-12-05', 100.00);

        $errors = $this->errors(fn () => $this->split($bill, [$this->a->id => '30.00', $this->b->id => '69.99']));

        $this->assertSame([__('utilities.split.total', ['sum' => '99,99', 'total' => '100,00', 'diff' => '0,01'])], $errors['total']);
        $over = $this->errors(fn () => $this->split($bill, [$this->a->id => '30.00', $this->b->id => '70.01']));
        $this->assertSame([__('utilities.split.total', ['sum' => '100,01', 'total' => '100,00', 'diff' => '0,01'])], $over['total']);
        $this->assertSame([['utility_paid', null, '100.00']], $this->entries($bill));
        $this->assertTrue($bill->fresh()->isAwaitingSplit());
    }

    public function test_bad_amounts_and_foreign_properties_are_refused(): void
    {
        $bill = $this->bill('2026-12-05', 100.00);
        $other = $this->property();

        $this->assertArrayHasKey("amounts.{$this->a->id}", $this->errors(fn () => $this->split($bill, [$this->a->id => '-10', $this->b->id => '110'])));
        $this->assertArrayHasKey("amounts.{$this->a->id}", $this->errors(fn () => $this->split($bill, [$this->a->id => 'десет', $this->b->id => '100'])));
        $this->assertArrayHasKey("amounts.{$this->a->id}", $this->errors(fn () => $this->split($bill, [$this->a->id => '10.555', $this->b->id => '89.445'])));
        $this->assertSame([__('utilities.split.property')],
            $this->errors(fn () => $this->split($bill, [$this->a->id => '50', $other->id => '50']))['amounts']);
        $this->assertSame([['utility_paid', null, '100.00']], $this->entries($bill));
    }

    public function test_split_is_refused_when_not_waiting_for_a_wrong_subscriber_and_for_another_company(): void
    {
        $bill = $this->bill('2026-12-05', 100.00);
        $this->split($bill, [$this->a->id => '100']);
        $this->assertSame([__('utilities.split.not_waiting')], $this->errors(fn () => $this->split($bill, [$this->a->id => '100']))['bill']);

        $wrong = $this->wrongBill();
        $this->assertSame(__('utilities.split.wrong_method'), $this->splits()->splitBlocker($wrong));
        $this->assertSame([__('utilities.split.wrong_method')], $this->errors(fn () => $this->split($wrong, [$this->a->id => '12.34']))['bill']);
        $this->assertSame(0, LedgerEntry::query()->where('paid_utility_bill_id', $wrong->id)->where('kind', 'utility_split')->count());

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
        $this->assertSame([__('utilities.split.not_found')], $this->errors(fn () => $this->split($foreign, [$this->a->id => '70']))['bill']);
        $this->post("/utility-bills/{$foreign->id}/split", ['amounts' => [$this->a->id => '70']])->assertNotFound();
        $this->get("/utility-bills/{$foreign->id}/split")->assertNotFound();
        $this->assertSame(0, LedgerEntry::query()->withoutGlobalScopes()->where('paid_utility_bill_id', $foreign->id)->where('kind', 'utility_split')->count());
    }

    public function test_only_staff_who_decide_can_split_or_cancel(): void
    {
        $bill = $this->bill('2026-12-05', 100.00);
        $done = $this->bill('2026-12-06', 50.00);
        $this->split($done, [$this->a->id => '50']);
        $before = [$this->entries($bill), $this->entries($done)];

        foreach ([User::factory()->readOnly(), User::factory()->assignedPropertiesOnly()] as $factory) {
            $this->actingAs($factory->create(['company_id' => $this->staff->company_id]));
            foreach ([fn () => $this->split($bill, [$this->a->id => '100']), fn () => $this->splits()->cancelSplit($done->fresh())] as $action) {
                try {
                    $action();
                    $this->fail('Очаквах отказ.');
                } catch (AuthorizationException $e) {
                    $this->assertSame(__('utilities.split.forbidden'), $e->getMessage());
                }
            }
        }

        $this->assertSame($before, [$this->entries($bill), $this->entries($done)]);
    }

    // „Отмени разбивката“

    public function test_cancel_reverses_the_shares_and_the_bill_waits_again(): void
    {
        $this->lease($this->a);
        $bill = $this->bill('2026-12-05', 100.00);
        $this->split($bill, [$this->a->id => '30.00', $this->b->id => '70.00']);
        app(MonthWorksheet::class)->generate('2026-12');
        $this->assertSame(1, ChargeDraft::query()->where('paid_utility_bill_id', $bill->id)->count());

        $this->splits()->cancelSplit($bill->fresh());

        $this->assertSame([
            ['utility_paid', null, '100.00'],
            ['utility_split', null, '-100.00'], ['utility_split', $this->a->id, '30.00'], ['utility_split', $this->b->id, '70.00'],
            ['utility_split', $this->a->id, '-30.00'], ['utility_split', $this->b->id, '-70.00'], ['utility_split', null, '100.00'],
        ], $this->entries($bill));
        $this->assertTrue($bill->fresh()->isAwaitingSplit());
        $this->assertSame(0, ChargeDraft::query()->where('paid_utility_bill_id', $bill->id)->count(), 'редът в неиздадената таблица отпада');

        $this->split($bill, [$this->a->id => '45.00', $this->b->id => '55.00']);
        $this->assertSame([$this->a->id => '45.00', $this->b->id => '55.00'], app(UtilityBalances::class)->byProperty($this->staff->company_id));
    }

    public function test_cancel_is_refused_when_a_share_is_in_an_issued_statement(): void
    {
        $this->lease($this->a);
        $bill = $this->bill('2026-12-05', 100.00);
        $this->split($bill, [$this->a->id => '30.00', $this->b->id => '70.00']);
        app(MonthWorksheet::class)->generate('2026-12');
        app(Issuer::class)->issueMonth('2026-12');
        $before = $this->entries($bill);

        $errors = $this->errors(fn () => $this->splits()->cancelSplit($bill->fresh()));

        $this->assertStringContainsString('издадено известие', $errors['bill'][0]);
        $this->assertStringContainsString('ръчна корекция', $errors['bill'][0]);
        $this->assertSame($before, $this->entries($bill));
    }

    public function test_cancel_is_refused_for_a_bill_that_is_not_split_by_amounts(): void
    {
        $waiting = $this->bill('2026-12-05', 100.00);
        $this->assertSame([__('utilities.resplit.waiting')], $this->errors(fn () => $this->splits()->cancelSplit($waiting->fresh()))['bill']);

        $ratio = $this->bill('2026-12-05', 80.00, $this->subscriber('0055503', 'ratio'));
        $this->assertSame([__('utilities.split.not_split')], $this->errors(fn () => $this->splits()->cancelSplit($ratio->fresh()))['bill']);
        $this->assertSame(0, LedgerEntry::query()->where('kind', 'utility_split')->count());
    }

    public function test_movements_show_the_split_and_the_cancel(): void
    {
        $bill = $this->bill('2026-12-05', 100.00);
        $this->split($bill, [$this->a->id => '30.00', $this->b->id => '70.00']);
        $this->splits()->cancelSplit($bill->fresh());

        $kinds = collect(app(UtilityMovements::class)->for($this->account)['properties'])
            ->firstWhere('property_id', $this->a->id)['rows'];
        $this->assertSame([['split', '30.00'], ['unsplit', '-30.00']], array_map(fn ($r) => [$r['kind'], $r['amount']], $kinds));
        $this->assertSame('100.00', app(UtilityMovements::class)->for($this->account)['awaiting']);
    }

    // Excel

    public function test_excel_only_fills_the_form(): void
    {
        $bill = $this->bill('2026-12-05', 100.00);
        $file = $this->writeXlsx([
            ['Разбивка на газа (измислена)'],
            ["\u{00A0}№ имот ", 'Сума'],
            [$this->a->number, '30,00'],
            [(string) $this->b->number, 70],
            [99999, 5],
            [$this->c->number, 'много'],
            [$this->a->number, 1],
        ]);

        $response = $this->post("/utility-bills/{$bill->id}/split/excel", ['file' => new UploadedFile($file, 'razbivka.xlsx', null, null, true)]);

        $response->assertRedirect("/utility-bills/{$bill->id}/split");
        $response->assertSessionHasInput('amounts', [$this->a->id => '30.00', $this->b->id => '70.00']);
        $notes = session('excel_notes');
        $this->assertSame([
            __('utilities.split.excel.unknown', ['line' => 5, 'number' => '99999']),
            __('utilities.split.excel.amount', ['line' => 6, 'value' => 'много']),
            __('utilities.split.excel.repeated', ['line' => 7, 'number' => (string) $this->a->number]),
        ], $notes);
        $this->assertSame([['utility_paid', null, '100.00']], $this->entries($bill), 'файлът нищо не записва');
        $this->assertTrue($bill->fresh()->isAwaitingSplit());

        $this->get("/utility-bills/{$bill->id}/split")->assertOk()
            ->assertSee('name="amounts['.$this->a->id.']" value="30.00"', false)
            ->assertSee(__('utilities.split.excel.unknown', ['line' => 5, 'number' => '99999']));
    }

    public function test_excel_without_the_columns_is_refused(): void
    {
        $bill = $this->bill('2026-12-05', 100.00);
        $file = $this->writeXlsx([['Имот', 'Стойност'], [1, 2]]);

        $this->post("/utility-bills/{$bill->id}/split/excel", ['file' => new UploadedFile($file, 'x.xlsx', null, null, true)])
            ->assertRedirect()->assertSessionHasErrors(['file' => __('utilities.split.excel.columns')]);
    }

    // Екраните

    public function test_awaiting_rows_link_to_split_but_a_red_row_does_not(): void
    {
        $bill = $this->bill('2026-12-05', 100.00);
        $wrong = $this->wrongBill();

        $html = $this->get('/utility-unallocated')->assertOk()->getContent();

        $this->assertStringContainsString('href="/utility-bills/'.$bill->id.'/split"', $html);
        $this->assertStringNotContainsString('/utility-bills/'.$wrong->id.'/split', $html);
        $this->assertSame(1, substr_count($html, '>'.__('utilities.split.button').'<'));
        $this->get("/utility-bills/{$wrong->id}/split")->assertRedirect('/utility-unallocated')->assertSessionHasErrors(['bill' => __('utilities.split.wrong_method')]);
        $this->post("/utility-bills/{$wrong->id}/split", ['amounts' => [$this->a->id => '12.34']])->assertRedirect()->assertSessionHasErrors('bill');
        $file = $this->writeXlsx([['№ имот', 'сума'], [$this->a->number, '12.34']]);
        $this->post("/utility-bills/{$wrong->id}/split/excel", ['file' => new UploadedFile($file, 'x.xlsx', null, null, true)])
            ->assertRedirect('/utility-unallocated')->assertSessionHasErrors(['bill' => __('utilities.split.wrong_method')])->assertSessionMissing('excel_notes');
        $this->assertSame(0, LedgerEntry::query()->where('paid_utility_bill_id', $wrong->id)->where('kind', 'utility_split')->count());
    }

    public function test_staff_who_cannot_decide_see_no_split_button(): void
    {
        $this->bill('2026-12-05', 100.00);
        $reader = User::factory()->readOnly()->create(['company_id' => $this->staff->company_id]);
        $reader->forceFill(self::twoFactor())->save();
        $this->actingAs($reader);

        $html = $this->get('/utility-unallocated')->assertOk()->getContent();
        $this->assertStringNotContainsString('/split"', $html);
    }

    public function test_split_page_and_save(): void
    {
        $bill = $this->bill('2026-12-05', 100.00);

        $this->get("/utility-bills/{$bill->id}/split")->assertOk()
            ->assertSee('№ '.$this->a->number)->assertSee('№ '.$this->c->number)
            ->assertSee('100,00')->assertSee('name="amounts['.$this->b->id.']"', false)
            ->assertSee('name="file"', false);

        $this->post("/utility-bills/{$bill->id}/split", ['amounts' => [$this->a->id => '40', $this->b->id => '50']])
            ->assertRedirect()->assertSessionHasErrors('total');
        $this->assertTrue($bill->fresh()->isAwaitingSplit());

        $this->post("/utility-bills/{$bill->id}/split", ['amounts' => [$this->a->id => '40', $this->b->id => '60']])
            ->assertRedirect('/utility-unallocated#awaiting-split')->assertSessionHas('status', __('utilities.split.done'));
        $this->assertFalse($bill->fresh()->isAwaitingSplit());
    }

    public function test_card_offers_cancel_for_bills_split_by_amounts(): void
    {
        $bill = $this->bill('2026-12-05', 100.00);
        $this->split($bill, [$this->a->id => '30.00', $this->b->id => '70.00']);

        $html = $this->get("/utility-accounts/{$this->account->id}")->assertOk()->getContent();

        $this->assertStringContainsString('action="/utility-bills/'.$bill->id.'/cancel-split"', $html);
        $this->assertStringNotContainsString('action="/utility-bills/'.$bill->id.'/resplit"', $html);
        $this->assertStringContainsString('>'.__('utilities.split.cancel_button').'</button>', $html);

        $this->post("/utility-bills/{$bill->id}/cancel-split")->assertRedirect("/utility-accounts/{$this->account->id}")
            ->assertSessionHas('status', __('utilities.split.cancelled'));
        $this->assertTrue($bill->fresh()->isAwaitingSplit());
    }
}
