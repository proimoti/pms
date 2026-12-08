<?php

namespace Tests\Feature\Utilities;

use App\Models\LeaseContract;
use App\Models\PaidUtilityBill;
use App\Models\Property;
use App\Models\Provider;
use App\Models\Statement;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserProperty;
use App\Models\UtilityAccount;
use App\Services\Charges\Issuer;
use App\Services\Charges\MonthWorksheet;
use App\Services\Payments\ManualOperationService;
use App\Services\Utilities\UtilityAccountService;
use App\Services\Utilities\UtilityDecisions;
use App\Services\Utilities\UtilityImporter;
use App\Services\Utilities\UtilityMovements;
use Carbon\CarbonImmutable;
use Tests\Feature\Contracts\ContractTestCase;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\UtilityFiles;

/**
 * „Движение по 407“ за абонат (решено 08.12.2026): за всеки имот на абоната
 * хронологично всички записи по 407 — платена сметка (при общ абонат с дяла),
 * начислено в известие, „за сметка на управителя“ и отмяната му, ръчна
 * операция и сторното ѝ; решение „към следващия наемател“ като бележка без
 * сума. С дата, сума, основание и текущо салдо; отгоре салдото по имот и общо.
 * Записите на други абонати на същия имот не се броят.
 *
 * Пример: общ абонат за газ на № A (60%) и № B (40%); в № A живее наемател
 * от 01.11.2026, № B е празен. Сметка 100 € на 05.12 и 50 € на 10.12.
 * Само измислени номера, имена и суми.
 */
class UtilityMovementsTest extends ContractTestCase
{
    use UtilityFiles;

    private Property $a;

    private Property $b;

    private UtilityAccount $gas;

    private UtilityAccount $power;

    private LeaseContract $lease;

    private int $ref = 870000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->staff->forceFill(['is_company_admin' => true] + self::twoFactor())->save();
        $this->travelTo(CarbonImmutable::parse('2026-12-06 09:00:00'));

        $this->a = $this->property();
        $this->b = $this->property();
        $this->percentContract([$this->a, $this->b]);
        $tenant = Tenant::factory()->create(['name' => 'Наемател Измислен']);
        $this->lease = $this->leaseContract([], ['tenant_id' => $tenant->id, 'signed_on' => '2026-11-01',
            'lines' => [['property_id' => $this->a->id, 'rent' => '500.00']]]);

        $gasProvider = Provider::query()->create(['name' => 'Газ Измислен', 'easypay_name' => 'IZM GAZ']);
        $powerProvider = Provider::query()->create(['name' => 'Ток Измислен', 'easypay_name' => 'IZM EL']);
        $this->gas = app(UtilityAccountService::class)->create([
            'provider_id' => $gasProvider->id, 'number' => '0055501', 'kind' => 'gas', 'billing' => 'actual', 'valid_from' => '2026-01-01',
            'properties' => [['property_id' => $this->a->id, 'share' => '60.00'], ['property_id' => $this->b->id, 'share' => '40.00']],
        ]);
        // Друг абонат на № A: неговите записи не са в движението на газа.
        $this->power = app(UtilityAccountService::class)->create([
            'provider_id' => $powerProvider->id, 'number' => '0077701', 'kind' => 'electricity', 'billing' => 'actual', 'valid_from' => '2026-01-01',
            'properties' => [['property_id' => $this->a->id]],
        ]);
    }

    /** Потвърдена втора стъпка при входа: без нея страниците пренасочват към входа. */
    private static function twoFactor(): array
    {
        $raw = User::factory()->withTwoFactor(app(Google2FA::class)->generateSecretKey())->raw(['company_id' => null]);

        return array_intersect_key($raw, array_flip(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at']));
    }

    private function bill(UtilityAccount $account, string $provider, string $paidAt, float $amount): PaidUtilityBill
    {
        $this->ref++;
        app(UtilityImporter::class)->import($this->easypayFile([
            ['ref' => $this->ref, 'date' => "{$paidAt} 10:00:00", 'number' => (int) $account->number, 'provider' => $provider, 'amount' => $amount],
        ]), 'f.xlsx');

        return PaidUtilityBill::query()->where('reference', (string) $this->ref)->sole();
    }

    private function manual(UtilityAccount $account, Property $property, string $amount, string $reason)
    {
        return app(ManualOperationService::class)->record([
            'operated_on' => now()->format('d.m.Y'), 'amount' => $amount, 'reason' => $reason,
            'debit' => ['account' => '407', 'utility_account_id' => $account->id, 'property_id' => $property->id],
            'credit' => ['account' => 'income'],
        ]);
    }

    /** Целият пример: две сметки, издаден декември, решение и отмяна, ръчна операция и сторно. */
    private function story(): array
    {
        $first = $this->bill($this->gas, 'IZM GAZ', '2026-12-05', 100.00);
        $this->bill($this->power, 'IZM EL', '2026-12-05', 33.00);

        $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00:00'));
        app(MonthWorksheet::class)->generate('2026-12');
        app(Issuer::class)->issueMonth('2026-12');
        $decision = app(UtilityDecisions::class)->toManager($first, $this->b->id, 'празен, за наша сметка');

        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00'));
        app(UtilityDecisions::class)->cancel($decision, 'ще се търси от собственика');

        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00:00'));
        $second = $this->bill($this->gas, 'IZM GAZ', '2026-12-10', 50.00);

        $this->travelTo(CarbonImmutable::parse('2026-12-15 09:00:00'));
        $operation = $this->manual($this->gas, $this->a, '5.00', 'връщане от доставчика');
        $this->manual($this->power, $this->a, '7.00', 'друг абонат');

        $this->travelTo(CarbonImmutable::parse('2026-12-16 09:00:00'));
        $reversal = app(ManualOperationService::class)->reverse($operation, 'сгрешена операция');

        return [$first, $second, $operation, $reversal];
    }

    private function movements(): array
    {
        return app(UtilityMovements::class)->for($this->gas);
    }

    /** Редовете на един имот: [дата, вид, сума, салдо]. */
    private function rows(Property $property): array
    {
        $section = collect($this->movements()['properties'])->firstWhere('property_id', $property->id);

        return array_map(fn (array $row) => [$row['date'], $row['kind'], $row['amount'], $row['balance']], $section['rows']);
    }

    public function test_rows_per_property_in_date_order_with_running_balance(): void
    {
        $this->story();

        $this->assertSame([
            ['2026-12-05', 'paid', '60.00', '60.00'],
            ['2026-12-07', 'issue', '-60.00', '0.00'],
            ['2026-12-10', 'paid', '30.00', '30.00'],
            ['2026-12-15', 'manual', '5.00', '35.00'],
            ['2026-12-16', 'manual_reversal', '-5.00', '30.00'],
        ], $this->rows($this->a));

        $this->assertSame([
            ['2026-12-05', 'paid', '40.00', '40.00'],
            ['2026-12-07', 'manager', '-40.00', '0.00'],
            ['2026-12-08', 'manager_cancel', '40.00', '40.00'],
            ['2026-12-10', 'paid', '20.00', '60.00'],
        ], $this->rows($this->b));
    }

    public function test_rows_follow_the_payment_date_not_the_import_order(): void
    {
        $this->bill($this->gas, 'IZM GAZ', '2026-12-05', 100.00);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00:00'));
        $this->bill($this->gas, 'IZM GAZ', '2026-12-03', 50.00); // по-стар файл, внесен по-късно

        $this->assertSame([
            ['2026-12-03', 'paid', '30.00', '30.00'],
            ['2026-12-05', 'paid', '60.00', '90.00'],
        ], $this->rows($this->a));
    }

    public function test_balances_per_property_and_total_in_the_subscribers_order(): void
    {
        $this->story();
        $movements = $this->movements();

        $this->assertSame([[$this->a->id, '30.00'], [$this->b->id, '60.00']],
            array_map(fn (array $p) => [$p['property_id'], $p['balance']], $movements['properties']));
        $this->assertSame('90.00', $movements['total']);
    }

    public function test_rows_link_to_their_bill_statement_and_operation(): void
    {
        [$first, $second, $operation, $reversal] = $this->story();
        $rows = collect($this->movements()['properties'])->firstWhere('property_id', $this->a->id)['rows'];
        $statement = Statement::query()->where('lease_contract_id', $this->lease->id)->sole();

        $this->assertSame([$first->id, $first->id, $second->id, null, null], array_column($rows, 'bill_id'));
        $this->assertSame([null, $statement->id, null, null, null], array_column($rows, 'statement_id'));
        $this->assertSame([null, null, null, $operation->id, $reversal->id], array_column($rows, 'manual_operation_id'));
    }

    public function test_next_tenant_decision_is_a_note_without_amount(): void
    {
        $first = $this->bill($this->gas, 'IZM GAZ', '2026-12-05', 100.00);
        $next = $this->leaseContract([], ['signed_on' => '2026-12-01', 'lines' => [['property_id' => $this->b->id, 'rent' => '400.00']]]);

        $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00:00'));
        app(UtilityDecisions::class)->toNextTenant($first, $this->b->id, $next, 'по уговорка');

        $this->assertSame([
            ['2026-12-05', 'paid', '40.00', '40.00'],
            ['2026-12-07', 'next_tenant', null, '40.00'],
        ], $this->rows($this->b));
    }

    public function test_cancelled_next_tenant_decision_is_not_shown(): void
    {
        $first = $this->bill($this->gas, 'IZM GAZ', '2026-12-05', 100.00);
        $next = $this->leaseContract([], ['signed_on' => '2026-12-01', 'lines' => [['property_id' => $this->b->id, 'rent' => '400.00']]]);
        $decision = app(UtilityDecisions::class)->toNextTenant($first, $this->b->id, $next, 'по уговорка');
        app(UtilityDecisions::class)->cancel($decision, 'наемателят отказа');

        $this->assertSame([['2026-12-05', 'paid', '40.00', '40.00']], $this->rows($this->b));
    }

    public function test_property_without_entries_shows_zero(): void
    {
        $movements = $this->movements();

        $this->assertSame([[$this->a->id, '0.00', []], [$this->b->id, '0.00', []]],
            array_map(fn (array $p) => [$p['property_id'], $p['balance'], $p['rows']], $movements['properties']));
        $this->assertSame('0.00', $movements['total']);
    }

    // Екранът

    public function test_screen_shows_balances_rows_and_their_basis(): void
    {
        [$first, , $operation, $reversal] = $this->story();
        $statement = Statement::query()->where('lease_contract_id', $this->lease->id)->sole();

        $html = $this->get("/utility-accounts/{$this->gas->id}/movements")->assertOk()->getContent();

        $this->assertStringContainsString('Движение по 407', $html);
        $this->assertStringContainsString('№ '.$this->a->number, $html);
        $this->assertStringContainsString('№ '.$this->b->number, $html);
        $this->assertStringContainsString('90,00', $html);
        $this->assertStringContainsString('Платена сметка', $html);
        $this->assertStringContainsString('Превод № '.$first->reference, $html);
        $this->assertStringContainsString('дял 60,00 % от 100,00 €', $html);
        $this->assertStringContainsString('Начислено в известие', $html);
        $this->assertStringContainsString('href="/statements/'.$statement->id.'"', $html);
        $this->assertStringContainsString('Наемател Измислен', $html);
        $this->assertStringContainsString('За сметка на управителя', $html);
        $this->assertStringContainsString('празен, за наша сметка', $html);
        $this->assertStringContainsString('Отменено „за сметка на управителя“', $html);
        $this->assertStringContainsString('Ръчна операция № '.$operation->number, $html);
        $this->assertStringContainsString('Сторно на ръчна операция № '.$operation->number, $html);
        $this->assertStringContainsString('сгрешена операция', $html);
        $this->assertStringNotContainsString('друг абонат', $html);
        unset($reversal);
    }

    public function test_one_property_subscriber_shows_no_share(): void
    {
        $this->bill($this->power, 'IZM EL', '2026-12-05', 33.00);

        $html = $this->get("/utility-accounts/{$this->power->id}/movements")->assertOk()->getContent();

        $this->assertStringContainsString('Платена сметка', $html);
        $this->assertStringNotContainsString('дял ', $html);
    }

    public function test_subscriber_card_links_to_the_movements(): void
    {
        $this->get("/utility-accounts/{$this->gas->id}")->assertOk()
            ->assertSee('href="/utility-accounts/'.$this->gas->id.'/movements"', false)
            ->assertSee('Движение по 407');
    }

    // Достъп и фирми

    public function test_read_only_staff_sees_the_movements(): void
    {
        $this->story();
        $this->actingAs(User::factory()->readOnly()->create(['company_id' => $this->staff->company_id] + self::twoFactor()));

        $this->get("/utility-accounts/{$this->gas->id}/movements")->assertOk()->assertSee('90,00');
    }

    public function test_assigned_only_staff_sees_only_their_properties(): void
    {
        $this->story();
        $assigned = User::factory()->assignedPropertiesOnly()->create(['company_id' => $this->staff->company_id]);
        UserProperty::query()->create(['user_id' => $assigned->id, 'property_id' => $this->a->id]);
        $this->actingAs($assigned);

        $movements = $this->movements();
        $this->assertSame([$this->a->id], array_column($movements['properties'], 'property_id'));
        $this->assertSame('30.00', $movements['total']);
    }

    public function test_company_a_does_not_see_movements_of_company_b(): void
    {
        $foreign = $this->inOtherCompany(function () {
            $provider = Provider::query()->create(['name' => 'Друг Газ', 'easypay_name' => 'DRUG GAZ']);
            $property = $this->property();
            $account = app(UtilityAccountService::class)->create([
                'provider_id' => $provider->id, 'number' => '999', 'kind' => 'gas', 'billing' => 'actual',
                'valid_from' => '2026-01-01', 'properties' => [['property_id' => $property->id]],
            ]);
            app(UtilityImporter::class)->import($this->easypayFile([
                ['ref' => 1, 'date' => '2026-12-05 10:00:00', 'number' => 999, 'provider' => 'DRUG GAZ', 'amount' => 70],
            ]), 'f.xlsx');

            return $account;
        });

        $this->get("/utility-accounts/{$foreign->id}/movements")->assertNotFound();
        $this->assertSame([], app(UtilityMovements::class)->for($foreign)['properties']);
    }
}
