<?php

namespace Tests\Feature\Payments;

use App\Enums\OwnerContractType;
use App\Models\Fund;
use App\Models\FundProperty;
use App\Models\LeaseContract;
use App\Models\LedgerEntry;
use App\Models\ManualOperation;
use App\Models\OwnerContract;
use App\Models\Property;
use App\Models\Provider;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Services\Charges\Issuer;
use App\Services\Charges\MonthWorksheet;
use App\Services\LeaseContractService;
use App\Services\OwnerContractService;
use App\Services\Payments\ManualOperationService;
use App\Services\Utilities\UtilityAccountService;
use App\Services\Utilities\UtilityImporter;
use Carbon\CarbonImmutable;
use Tests\Feature\Screens\ScreenTestCase;
use Tests\Support\UtilityFiles;

/**
 * Ръчна операция (PROJECT.md, т. 8, 05.12.2026), стъпка 3: екранът и бутоните.
 *
 * - екран „Ръчни операции“ в менюто до „Плащания“, само за администратора;
 * - бутон „Ръчна операция“ от картата на фонда, договора за наем, договора за
 *   управление и абоната: формата идва с попълнена едната страна;
 * - сметка от падащ списък и аналитика (договор и имот, абонат и по избор
 *   платена сметка, фонд); „влиза в експорта“ по правилото; под „Основание“
 *   бележка, когато основанието се вижда от клиента в портала (418, 408, 491);
 * - преглед на салдата преди и след, без запис; после „Запиши“;
 * - сторно с бутон и причина.
 *
 * Пример: договор за наем за № 801 (300) и № 802 (200) от 01.12.2026, договор
 * за управление „Собствен“, фонд с № 801, абонат за ток на № 802. Декември е
 * издаден: наемателят дължи 500. „Днес“ е 10.01.2027. Само измислени данни.
 */
class ManualOperationScreenTest extends ScreenTestCase
{
    use UtilityFiles;

    private User $admin;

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
        $this->admin = $this->staff(['is_company_admin' => true]);
        $this->first = $this->record(Property::class, ['number' => 801]);
        $this->second = $this->record(Property::class, ['number' => 802]);
        $tenant = $this->record(Tenant::class, ['name' => 'Дора Измислена']);
        $this->actingAs($this->admin);

        $this->management = app(OwnerContractService::class)->create(['type' => OwnerContractType::Own, 'signed_on' => '2026-01-01',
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
        $this->meter = app(UtilityAccountService::class)->create(['provider_id' => $provider->id, 'number' => '0088888', 'kind' => 'electricity',
            'billing' => 'actual', 'valid_from' => '2026-12-01', 'properties' => [['property_id' => $this->second->id]]]);
    }

    /** Данните на формата: дебит 418 (№ 801) срещу каса. */
    private function form(array $extra = []): array
    {
        return array_replace_recursive([
            'operated_on' => '08.01.2027', 'amount' => '40,00', 'reason' => 'Отстъпка за ремонт (измислено)',
            'debit' => ['account' => 'cash'],
            'credit' => ['account' => '418', 'lease_contract_id' => $this->lease->id, 'property_id' => $this->first->id],
        ], $extra);
    }

    private function nonAdmin(): User
    {
        auth()->logout();
        $user = $this->staff();
        $this->actingAs($user);

        return $user;
    }

    public function test_menu_and_screen_only_for_the_company_admin(): void
    {
        $this->get('/manual-operations')->assertOk()->assertSee('Ръчни операции')->assertSee('href="/manual-operations"', false);
        $this->get('/payments')->assertOk()->assertSee('href="/manual-operations"', false);

        $this->nonAdmin();
        $this->get('/payments')->assertOk()->assertDontSee('href="/manual-operations"', false);
        $this->get('/manual-operations')->assertForbidden();
        $this->get('/manual-operations/create')->assertForbidden();
        $this->post('/manual-operations', $this->form())->assertForbidden();
        $this->assertSame(0, ManualOperation::query()->count());
    }

    public function test_cards_have_the_button_with_one_side_filled_in(): void
    {
        $links = [
            "/lease-contracts/{$this->lease->id}" => 'debit[account]=418&amp;debit[lease_contract_id]='.$this->lease->id,
            "/owner-contracts/{$this->management->id}" => 'debit[account]=408&amp;debit[owner_contract_id]='.$this->management->id,
            "/funds/{$this->fund->id}" => 'debit[account]=fund&amp;debit[fund_id]='.$this->fund->id,
            "/utility-accounts/{$this->meter->id}" => 'debit[account]=407&amp;debit[utility_account_id]='.$this->meter->id,
        ];
        foreach ($links as $card => $query) {
            $this->get($card)->assertOk()->assertSee('/manual-operations/create?'.$query, false);
        }

        $this->nonAdmin();
        foreach (array_keys($links) as $card) {
            $this->get($card)->assertOk()->assertDontSee('/manual-operations/create', false);
        }
    }

    public function test_form_comes_with_the_side_from_the_card(): void
    {
        $this->record(Property::class, ['number' => 803]); // не е в договора
        $page = $this->get('/manual-operations/create?debit[account]=418&debit[lease_contract_id]='.$this->lease->id)->assertOk();
        $page->assertSee('<option value="418" selected', false);
        $page->assertSee('<option value="'.$this->lease->id.'" selected', false);
        // Имотите са тези от договора.
        $select = \Illuminate\Support\Str::betweenFirst($page->getContent(), 'id="debit_property_id"', '</select>');
        $this->assertStringContainsString('№ 801', $select);
        $this->assertStringContainsString('№ 802', $select);
        $this->assertStringNotContainsString('№ 803', $select);
        // 418: основанието се вижда от клиента; без каса или банка — влиза в експорта.
        $page->assertSee('<p class="portal-note">Основанието се вижда от клиента в портала', false);
        $page->assertSee('name="in_export" value="1" checked', false);

        $fund = $this->get('/manual-operations/create?debit[account]=fund&debit[fund_id]='.$this->fund->id)->assertOk();
        $fund->assertSee('<option value="fund" selected', false)->assertSee('<option value="'.$this->fund->id.'" selected', false);
        $fund->assertSee('class="portal-note" hidden', false);

        $meter = $this->get('/manual-operations/create?debit[account]=407&debit[utility_account_id]='.$this->meter->id)->assertOk();
        $meter->assertSee('<option value="'.$this->meter->id.'" selected', false)->assertSee('0088888');
    }

    public function test_preview_shows_the_balances_before_and_after_and_saves_nothing(): void
    {
        // Друг договор за наем с дълг 70: не влиза в салдото на този договор.
        $other = app(LeaseContractService::class)->create(['tenant_id' => $this->record(Tenant::class, ['name' => 'Ева Измислена'])->id,
            'signed_on' => '2026-12-01', 'lines' => [['property_id' => $this->record(Property::class, ['number' => 803])->id, 'rent' => '100']]]);
        app(ManualOperationService::class)->record($this->form(['debit' => ['account' => '418', 'lease_contract_id' => $other->id, 'property_id' => $other->lines()->value('property_id')],
            'credit' => ['account' => 'income', 'lease_contract_id' => null, 'property_id' => null], 'amount' => '70']));

        $entries = LedgerEntry::query()->count();
        $operations = ManualOperation::query()->count();
        $page = $this->post('/manual-operations', $this->form(['preview' => '1']))->assertOk();

        // 418 по договора: 500,00 преди, 460,00 след; касата не е в книгата.
        $page->assertSee('Преглед')->assertSee('418 Наемател')->assertSee('500,00')->assertSee('460,00');
        $page->assertSee('name="confirm" value="1"', false);
        // С каса: по подразбиране не влиза в експорта.
        $page->assertSee('name="in_export" value="1" >', false);
        $page->assertDontSee('570,00');
        $this->assertSame($operations, ManualOperation::query()->count());
        $this->assertSame($entries, LedgerEntry::query()->count());
    }

    /**
     * 407 (решено 08.12.2026): „Салдо преди“ е за избрания абонат и имот, както в
     * „Движение по 407“, а не за всички абонати на имота; надписът го казва.
     */
    public function test_preview_of_407_shows_the_balance_of_the_chosen_account_and_property(): void
    {
        // Друг абонат (вода, общ за № 801 и № 802 по 50%) с неначислена сметка 14,74: по 7,37 на имот.
        $waterProvider = Provider::query()->create(['name' => 'Вода Измислена', 'easypay_name' => 'IZM VODA']);
        $water = app(UtilityAccountService::class)->create(['provider_id' => $waterProvider->id, 'number' => '0099999', 'kind' => 'water',
            'billing' => 'actual', 'valid_from' => '2026-12-01',
            'properties' => [['property_id' => $this->first->id, 'share' => '50'], ['property_id' => $this->second->id, 'share' => '50']]]);
        app(UtilityImporter::class)->import($this->easypayFile([
            ['ref' => 990001, 'date' => '2027-01-05 10:00:00', 'number' => 99999, 'provider' => 'IZM VODA', 'amount' => 14.74],
        ]), 'f.xlsx');
        $form = fn (UtilityAccount $account) => $this->form([
            'amount' => '5,00', 'debit' => ['account' => '407', 'utility_account_id' => $account->id, 'property_id' => $this->second->id],
            'credit' => ['account' => 'income', 'lease_contract_id' => null, 'property_id' => null],
        ]);
        $before = fn (UtilityAccount $account) => app(ManualOperationService::class)
            ->balances(app(ManualOperationService::class)->validate($form($account)))[0]['before'];

        $this->assertSame(0, $before($this->meter));
        $this->assertSame(737, $before($water), 'само частта на № 802, не цялата сметка');

        $this->post('/manual-operations', $form($this->meter) + ['preview' => '1'])->assertOk()
            ->assertSee('абонат № 0088888, имот № 802')->assertSee('5,00')->assertDontSee('7,37')->assertDontSee('12,37');
        $this->post('/manual-operations', $form($water) + ['preview' => '1'])->assertOk()
            ->assertSee('абонат № 0099999, имот № 802')->assertSee('7,37')->assertSee('12,37')->assertDontSee('19,74');
    }

    public function test_preview_with_errors_returns_to_the_form_and_saves_nothing(): void
    {
        $this->from('/manual-operations/create')->post('/manual-operations', $this->form(['amount' => '0', 'preview' => '1']))
            ->assertRedirect('/manual-operations/create')->assertSessionHasErrors(['amount']);
        $this->post('/manual-operations', $this->form(['credit' => ['property_id' => 999999], 'confirm' => '1']))
            ->assertSessionHasErrors(['credit.property_id']);
        $this->assertSame(0, ManualOperation::query()->count());
    }

    public function test_save_records_the_operation_and_shows_it(): void
    {
        $response = $this->post('/manual-operations', $this->form(['confirm' => '1', 'in_export' => '1']));
        $operation = ManualOperation::query()->sole();
        $response->assertRedirect('/manual-operations/'.$operation->id);
        $this->assertTrue($operation->in_export);
        $this->assertSame('40.00', (string) $operation->amount);

        $this->get('/manual-operations/'.$operation->id)->assertOk()
            ->assertSee('Ръчна операция № 1')->assertSee('Отстъпка за ремонт (измислено)')->assertSee('Каса')->assertSee('418 Наемател')
            ->assertSee('договор за наем № '.$this->lease->number)->assertSee('имот № 801');
        $this->get('/manual-operations')->assertOk()->assertSee('Отстъпка за ремонт (измислено)')->assertSee('40,00');
    }

    public function test_export_flag_follows_the_choice(): void
    {
        $this->post('/manual-operations', $this->form(['confirm' => '1', 'in_export' => '0']));
        $this->assertFalse(ManualOperation::query()->sole()->in_export);
    }

    public function test_reverse_with_a_reason_from_the_operation_screen(): void
    {
        $operation = app(ManualOperationService::class)->record($this->form());
        $this->get('/manual-operations/'.$operation->id)->assertOk()->assertSee('action="/manual-operations/'.$operation->id.'/reverse"', false);

        $this->post('/manual-operations/'.$operation->id.'/reverse', ['reason' => ''])->assertSessionHasErrors(['reason']);
        $this->assertSame(1, ManualOperation::query()->count());

        $this->post('/manual-operations/'.$operation->id.'/reverse', ['reason' => 'Грешна сума (измислено)'])
            ->assertRedirect('/manual-operations/'.$operation->id);
        $reversal = ManualOperation::query()->where('reversal_of_id', $operation->id)->sole();
        $this->get('/manual-operations/'.$operation->id)->assertOk()->assertSee('Сторнирана с № '.$reversal->number)
            ->assertDontSee('action="/manual-operations/'.$operation->id.'/reverse"', false);
        $this->get('/manual-operations/'.$reversal->id)->assertOk()->assertSee('Сторно на № '.$operation->number)->assertSee('Грешна сума (измислено)')
            ->assertDontSee('/reverse"', false);

        $this->nonAdmin();
        $this->post('/manual-operations/'.$operation->id.'/reverse', ['reason' => 'Пак (измислено)'])->assertForbidden();
    }

    public function test_company_b_does_not_see_company_a_operations(): void
    {
        $operation = app(ManualOperationService::class)->record($this->form());
        auth()->logout();
        $this->actingAs($this->staff(['is_company_admin' => true], $this->otherCompany));

        $this->get('/manual-operations')->assertOk()->assertDontSee('Отстъпка за ремонт (измислено)');
        $this->get('/manual-operations/'.$operation->id)->assertNotFound();
        $this->post('/manual-operations/'.$operation->id.'/reverse', ['reason' => 'Чуждо (измислено)'])->assertNotFound();
        // Записи на фирма А не идват в списъците на формата.
        $this->get('/manual-operations/create')->assertOk()->assertDontSee('0088888')->assertDontSee('Вход Измислен');
    }
}
