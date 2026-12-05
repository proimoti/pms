<?php

namespace Tests\Feature\Screens;

use App\Enums\OwnerContractType;
use App\Enums\PaymentMethod;
use App\Models\Owner;
use App\Models\Property;
use App\Models\Tenant;
use App\Services\LeaseContractService;
use App\Services\OwnerContractService;
use Illuminate\Support\Str;
use Tests\Support\Funds;

/**
 * Първи списък с промени по екраните (05.12.2026), стъпка 1: началната
 * страница и надписите. Само екрани, без промяна в изчисленията.
 *
 * - началната страница: без „тестова среда“; невлязъл → входът, влязъл → „Начало“;
 * - „Преотдаване, ЮЛ“ и „Преотдаване, ФЛ“ (кодът и данните не се сменят);
 * - в менюто „Договори за наем“ е преди „Договори за управление“;
 * - картите на договорите: „Дата на договора“ и „Срок“; бенефициентът
 *   собственик е с надпис „собственик“;
 * - „Начисления“, свободни имоти: „Дължимо към собственика за периода“;
 * - „аналитика“ → „аналитична сметка“ или „аналитичност“; фондът е
 *   „Номер на фонда (за счетоводството)“, без името на програмата.
 *
 * Само измислени данни.
 */
class ScreenTextsTest extends ScreenTestCase
{
    use Funds;

    public function test_guest_goes_to_the_login_and_staff_to_the_home_page(): void
    {
        $this->get('/')->assertRedirect('/login');

        $this->actingAs($this->staff());
        $this->get('/')->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk()->assertDontSee('тестова среда');
    }

    public function test_sublease_types_have_short_names(): void
    {
        $this->assertSame('Преотдаване, ЮЛ', __('contracts.types.sublease_legal'));
        $this->assertSame('Преотдаване, ФЛ', __('contracts.types.sublease_individual'));
        // Кодът не се сменя.
        $this->assertSame('sublease_legal', OwnerContractType::SubleaseLegal->value);
        $this->assertSame('sublease_individual', OwnerContractType::SubleaseIndividual->value);

        $this->actingAs($this->staff());
        $this->get('/owner-contracts/create')->assertSee('Преотдаване, ЮЛ')->assertSee('Преотдаване, ФЛ')
            ->assertDontSee('собственик юридическо лице')->assertDontSee('собственик физическо лице');
    }

    public function test_menu_lists_lease_contracts_before_owner_contracts(): void
    {
        $this->actingAs($this->staff());
        $page = $this->get('/dashboard')->getContent();

        $lease = strpos($page, 'href="/lease-contracts"');
        $owner = strpos($page, 'href="/owner-contracts"');
        $this->assertNotFalse($lease);
        $this->assertNotFalse($owner);
        $this->assertLessThan($owner, $lease, 'първо „Договори за наем“');
    }

    public function test_contract_cards_have_the_short_date_labels_and_owner_payee(): void
    {
        $property = $this->record(Property::class);
        $owner = app(OwnerContractService::class)->create([
            'company_id' => $this->company->id, 'type' => OwnerContractType::RepresentativePercent,
            'owner_id' => $this->record(Owner::class, ['name' => 'Иван Измислен'])->id, 'signed_on' => '2026-01-10',
            'commission_percent' => '10', 'payment_method' => PaymentMethod::Cash,
            'lines' => [['property_id' => $property->id]],
        ]);
        $lease = app(LeaseContractService::class)->create([
            'company_id' => $this->company->id, 'tenant_id' => $this->record(Tenant::class)->id, 'signed_on' => '2026-01-10',
            'lines' => [['property_id' => $property->id, 'rent' => '600', 'deposit' => '1200']],
        ]);
        $this->actingAs($this->staff());

        foreach (["/owner-contracts/{$owner->id}", "/lease-contracts/{$lease->id}"] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('<dt>Дата на договора</dt>', false)->assertSee('<dt>Срок</dt>', false)
                ->assertDontSee('(подписване)')->assertDontSee('(дата край)');
        }
        // Формите за нов договор и за поправка: също кратките надписи.
        foreach (['/owner-contracts/create', '/lease-contracts/create', "/owner-contracts/{$owner->id}/edit", "/lease-contracts/{$lease->id}/edit"] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('<label for="signed_on">Дата на договора *</label>', false)->assertSee('<label for="end_on">Срок</label>', false)
                ->assertDontSee('(подписване)')->assertDontSee('(дата край)');
        }
        $this->post('/owner-contracts', ['type' => 'representative_percent', 'owner_id' => $owner->owner_id, 'signed_on' => 'abc',
            'commission_percent' => '10', 'payment_method' => 'cash', 'lines' => [['property_id' => $property->id]]])->assertSessionHasErrors(['signed_on' => 'Полето „Дата на договора“ трябва да е вярна дата във вида дд.мм.гггг (например 31.12.2026).']);

        // Бенефициентът е самият собственик: само „собственик“.
        $page = $this->get("/owner-contracts/{$owner->id}")->assertDontSee('това е самият собственик')->getContent();
        $payees = Str::after($page, __('contracts.screens.fields.beneficiary'));
        $this->assertStringContainsString('<span class="muted">собственик</span>', $payees);

        // Картата на бенефициента: също „собственик“.
        $beneficiary = $owner->payeeOn('2026-03-01')->beneficiary;
        $this->get("/beneficiaries/{$beneficiary->id}")->assertOk()->assertDontSee('това е самият собственик')
            ->assertSeeInOrder(['собственик:', "/owners/{$beneficiary->owner_id}"], false);
    }

    public function test_texts_by_the_manual_operation_and_the_fund_do_not_name_the_program(): void
    {
        $this->assertStringContainsString('като ръчна операция в счетоводната програма.', __('manual.screen.intro'));
        $this->assertStringContainsString('се прави в счетоводната програма.', __('manual.errors.no_ledger_side'));
        $this->assertStringContainsString('пакет за експорт към счетоводната програма.', __('utilities.errors.fund_number_locked'));
        $this->assertStringStartsWith('В експорта към счетоводната програма е сметката', __('utilities.funds.number_hint'));
        foreach (['manual', 'utilities'] as $file) {
            $this->assertStringNotContainsString('Микроинвест', file_get_contents(lang_path("bg/{$file}.php")), $file);
        }
        // Менюто за експорта остава с името на програмата.
        $this->assertSame('Експорт към Микроинвест', __('registry.sections.export'));

        // Старата начална страница я няма.
        $this->assertFileDoesNotExist(resource_path('views/welcome.blade.php'));
    }

    public function test_free_properties_column_and_accounting_words(): void
    {
        $this->assertSame('Дължимо към собственика за периода', __('charges.screens.free_owner'));

        $this->assertSame('Сметки на разчетите (само синтетична сметка, аналитичните сметки се добавят сами)', __('export.settings.groups.synthetic'));
        $this->assertSame('Код на вида услуга (първо ниво на аналитичност в 407/вид/имот)', __('export.settings.groups.kinds'));
        $this->assertSame('Аналитична сметка, например 703/1.', __('export.settings.hints.account'));
        $this->assertSame('Сметка или аналитична сметка, например 501. Нужна е само ако има ръчна операция за експорт с тази страна.', __('export.settings.hints.manual'));
        $this->assertStringContainsString('липсва аналитична сметка', __('export.file.check_failed'));
        $this->assertSame('по аналитична сметка', __('export.compare.details'));
        $this->assertSame('Дебитът и кредитът не може да са една и съща аналитична сметка.', __('manual.errors.same_side'));
        $this->assertSame('Номер на фонда (за счетоводството)', __('utilities.funds.fields.number'));

        // На екраните (без файловете с текстове) думата „аналитика“ я няма.
        foreach (glob(lang_path('bg').'/*.php') as $file) {
            $this->assertDoesNotMatchRegularExpression('/аналитик[аи]/u', file_get_contents($file), basename($file));
        }

        $this->actingAs($this->staff());
        $fund = $this->fund([$this->record(Property::class)]);
        $this->get("/funds/{$fund->id}")->assertOk()->assertSee('Номер на фонда (за счетоводството)');
    }
}
