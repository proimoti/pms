<?php

namespace Tests\Feature\Screens;

use App\Models\PaidUtilityBill;
use App\Models\Property;
use App\Models\Provider;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Models\UtilityImportIssue;
use App\Services\LeaseContractService;
use App\Services\Utilities\UtilityAccountService;
use App\Services\Utilities\UtilityImporter;
use Tests\Support\UtilityFiles;

/**
 * „За решение“ под „Битови сметки“ (решено 11.12.2026): „За решение (внос)“ и
 * „Неразпределени сметки“ са една страница с табове и броя в скоби, като в
 * „Начисления“: „Внос“, „Чакат разбивка“, „Искат решение“ и „Чакат месеца“
 * (само за сведение). Отваря се първият таб, в който има нещо; „Чакат месеца“
 * не се брои. Старите адреси и редовете на Началото водят към новата страница
 * и таба. Само екрани: сметките и книгата не се пипат. Само измислени данни.
 */
class UtilityDecideScreenTest extends ScreenTestCase
{
    use UtilityFiles;

    private User $user;

    private Property $flat;

    private UtilityAccount $meter;

    private int $ref = 770000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->staff();
        $this->actingAs($this->user);
        $this->flat = $this->record(Property::class, ['number' => 101]);
        Provider::query()->create(['name' => 'Измислено Електро', 'easypay_name' => 'IZM EL']);
        $this->meter = app(UtilityAccountService::class)->create([
            'provider_id' => Provider::query()->sole()->id, 'number' => '0012345', 'kind' => 'electricity', 'billing' => 'actual',
            'valid_from' => '2026-01-01', 'properties' => [['property_id' => $this->flat->id]],
        ]);
    }

    private function import(int $number, float $amount): void
    {
        app(UtilityImporter::class)->import($this->easypayFile([
            ['ref' => ++$this->ref, 'date' => '2026-12-05 10:00:00', 'number' => $number, 'provider' => 'IZM EL', 'amount' => $amount],
        ]), 'f.xlsx');
    }

    /** Сметка за празния имот: „Искат решение“. */
    private function vacantBill(float $amount = 48.20): PaidUtilityBill
    {
        $this->import(12345, $amount);

        return PaidUtilityBill::query()->where('reference', (string) $this->ref)->sole();
    }

    /** Ред „за решение“ от вноса: непознат номер. */
    private function importIssue(): UtilityImportIssue
    {
        $this->import(4444, 15.00);

        return UtilityImportIssue::query()->where('reference', (string) $this->ref)->sole();
    }

    /** Сметка на абонат „по суми“: „Чакат разбивка“. */
    private function awaitingBill(): void
    {
        $second = $this->record(Property::class, ['number' => 102]);
        app(UtilityAccountService::class)->create([
            'provider_id' => Provider::query()->sole()->id, 'number' => '0066601', 'kind' => 'electricity', 'billing' => 'actual',
            'valid_from' => '2026-01-01', 'split_method' => 'amounts',
            'properties' => [['property_id' => $this->flat->id], ['property_id' => $second->id]],
        ]);
        $this->import(66601, 70.00);
    }

    /** Наемател в имота: сметката „чака месеца“. */
    private function waitingBill(): void
    {
        app(LeaseContractService::class)->create([
            'tenant_id' => $this->record(Tenant::class)->id, 'signed_on' => '2026-01-10',
            'lines' => [['property_id' => $this->flat->id, 'rent' => '500']],
        ]);
        $this->import(12345, 90.00);
    }

    /** @return array<string, string> таб → надпис (* = отворен) */
    private function tabs(string $html): array
    {
        $this->assertSame(1, preg_match('#<div class="tab-bar" role="tablist" data-tabs>(.*?)</div>#s', $html, $bar), 'Има табове.');
        preg_match_all('#<button type="button" role="tab" data-tab="([a-z-]+)" aria-selected="(true|false)">(.*?)</button>#su', $bar[1], $m, PREG_SET_ORDER);
        $tabs = [];
        foreach ($m as $tab) {
            $tabs[$tab[1]] = trim(preg_replace('/\s+/u', ' ', strip_tags($tab[3]))).($tab[2] === 'true' ? ' *' : '');
        }

        return $tabs;
    }

    /** Съдържанието на таба; „HIDDEN“ отпред, ако е скрит. */
    private function panel(string $html, string $tab): string
    {
        $this->assertSame(1, preg_match('#<section class="tab-panel" data-tab-panel="'.$tab.'"( hidden)?>(.*?)</section><!-- /'.$tab.' -->#s', $html, $m), "Няма таб {$tab}.");

        return ($m[1] !== '' ? 'HIDDEN' : '').$m[2];
    }

    private function page(string $query = ''): string
    {
        return $this->get('/utility-decide'.$query)->assertOk()->assertSee('<h1>'.__('registry.sections.utility-decide').'</h1>', false)->getContent();
    }

    // Табовете

    public function test_one_page_with_four_tabs_and_the_counts(): void
    {
        $this->importIssue();
        $this->awaitingBill();
        $this->vacantBill();

        $html = $this->page();

        $this->assertSame([
            'import' => 'Внос (1) *', 'awaiting' => 'Чакат разбивка (1)', 'decide' => 'Искат решение (1)', 'waiting' => 'Чакат месеца (0)',
        ], $this->tabs($html));
        $this->assertStringStartsNotWith('HIDDEN', $this->panel($html, 'import'));
        foreach (['awaiting', 'decide', 'waiting'] as $tab) {
            $this->assertStringStartsWith('HIDDEN', $this->panel($html, $tab));
        }
        // Съдържанието е в своя таб.
        $this->assertStringContainsString('4444', $this->panel($html, 'import'));
        $this->assertStringContainsString(__('utilities.import.retry'), $this->panel($html, 'import'));
        $this->assertStringContainsString('№ 0066601', $this->panel($html, 'awaiting'));
        $this->assertStringContainsString('id="awaiting-split"', $this->panel($html, 'awaiting'));
        $this->assertStringContainsString('48,20', $this->panel($html, 'decide'));
        $this->assertStringContainsString(__('utilities.unallocated.to_manager'), $this->panel($html, 'decide'));
        $this->assertStringNotContainsString('48,20', $this->panel($html, 'import'));
    }

    public function test_the_first_tab_with_something_is_open(): void
    {
        $this->vacantBill();
        $this->assertSame(['import' => 'Внос (0)', 'awaiting' => 'Чакат разбивка (0)', 'decide' => 'Искат решение (1) *', 'waiting' => 'Чакат месеца (0)'],
            $this->tabs($this->page()));

        $this->awaitingBill();
        $this->assertSame('Чакат разбивка (1) *', $this->tabs($this->page())['awaiting']);
    }

    public function test_waiting_bills_are_only_for_information_and_do_not_open_their_tab(): void
    {
        $this->waitingBill();

        $html = $this->page();

        $this->assertSame(['import' => 'Внос (0) *', 'awaiting' => 'Чакат разбивка (0)', 'decide' => 'Искат решение (0)', 'waiting' => 'Чакат месеца (1)'],
            $this->tabs($html));
        $this->assertStringContainsString('90,00', $this->panel($html, 'waiting'));
        $this->assertStringNotContainsString(__('utilities.unallocated.to_manager'), $this->panel($html, 'waiting'));
        $this->get('/dashboard')->assertOk()->assertDontSee('class="home-row" href="/utility-decide', false);
    }

    public function test_the_tab_from_the_address_is_open(): void
    {
        $this->vacantBill();

        $this->assertSame('Чакат месеца (0) *', $this->tabs($this->page('?tab=waiting'))['waiting']);
        $this->assertSame('Искат решение (1) *', $this->tabs($this->page('?tab=nonsense'))['decide']);
    }

    public function test_import_tab_keeps_the_ignored_and_imported_lists(): void
    {
        $issue = $this->importIssue();
        $this->post("/utility-issues/{$issue->id}/ignore", ['reason' => 'грешно платено (измислено)'])->assertRedirect('/utility-decide?tab=import');

        $this->assertStringNotContainsString('грешно платено', $this->panel($this->page('?tab=import'), 'import'));
        $html = $this->page('?tab=import&status=ignored');
        $this->assertSame('Внос (0) *', $this->tabs($html)['import'], 'броят е само на нерешените редове');
        $this->assertStringContainsString('грешно платено', $this->panel($html, 'import'));
        $this->assertStringStartsNotWith('HIDDEN', $this->panel($html, 'import'));
        $this->assertStringContainsString('href="/utility-decide?tab=import&amp;status=imported"', $html);
        $this->post("/utility-issues/{$issue->id}/unignore")->assertRedirect('/utility-decide?tab=import&status=ignored');
        $this->post('/utility-issues/retry')->assertRedirect('/utility-decide?tab=import');
    }

    public function test_actions_return_to_their_tab(): void
    {
        $bill = $this->vacantBill();

        $this->post('/utility-unallocated/manager', ['bill' => $bill->id, 'property' => $this->flat->id, 'reason' => 'празен'])
            ->assertRedirect('/utility-decide?tab=decide')->assertSessionHasNoErrors();
        $decision = \App\Models\UtilityDecision::query()->sole();
        $html = $this->page('?tab=decide');
        $this->assertStringContainsString(__('utilities.unallocated.decisions'), $this->panel($html, 'decide'), 'взетите решения са в „Искат решение“');
        $this->assertStringContainsString('празен', $this->panel($html, 'decide'));

        $this->post("/utility-decisions/{$decision->id}/cancel", ['reason' => 'грешка'])->assertRedirect('/utility-decide?tab=decide');
    }

    public function test_next_tenant_decision_returns_to_its_tab(): void
    {
        $bill = $this->vacantBill(); // ноември празен
        $next = app(LeaseContractService::class)->create([
            'tenant_id' => $this->record(Tenant::class)->id, 'signed_on' => '2026-12-01',
            'lines' => [['property_id' => $this->flat->id, 'rent' => '500']],
        ]);
        app(\App\Services\Charges\MonthWorksheet::class)->generate('2026-12');
        app(\App\Services\Charges\Issuer::class)->issueMonth('2026-12');

        $this->post('/utility-unallocated/next-tenant', ['bill' => $bill->id, 'property' => $this->flat->id, 'lease_contract_id' => $next->id, 'reason' => 'по уговорка'])
            ->assertRedirect('/utility-decide?tab=decide')->assertSessionHasNoErrors();
        $this->assertSame(1, \App\Models\UtilityDecision::query()->count());
    }

    public function test_read_only_staff_has_no_import_tab(): void
    {
        $this->importIssue();
        $this->vacantBill();
        $this->actingAs($this->readOnlyStaff());

        $html = $this->page('?tab=import');

        $this->assertSame(['awaiting' => 'Чакат разбивка (0)', 'decide' => 'Искат решение (1) *', 'waiting' => 'Чакат месеца (0)'], $this->tabs($html));
        $this->assertStringNotContainsString('4444', $html);
        $this->assertStringNotContainsString(__('utilities.unallocated.to_manager'), $html);
    }

    // Старите адреси, менюто и Началото

    public function test_old_addresses_lead_to_the_new_page_and_tab(): void
    {
        $this->get('/utility-issues')->assertRedirect('/utility-decide?tab=import');
        $this->get('/utility-issues?status=ignored')->assertRedirect('/utility-decide?tab=import&status=ignored');
        $this->get('/utility-unallocated')->assertRedirect('/utility-decide?tab=decide');
    }

    public function test_menu_has_one_item_for_both(): void
    {
        $html = $this->get('/utility-accounts')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#href="/utility-decide"[^>]*>'.preg_quote(__('registry.sections.utility-decide'), '#').'</a>#u', $html);
        $this->assertStringNotContainsString('href="/utility-issues"', $html);
        $this->assertStringNotContainsString('href="/utility-unallocated"', $html);
        $this->actingAs($this->readOnlyStaff());
        $this->get('/utility-accounts')->assertSee('href="/utility-decide"', false);
    }

    public function test_home_rows_lead_to_the_tabs(): void
    {
        $this->importIssue();
        $this->awaitingBill();
        $this->vacantBill();

        $html = $this->get('/dashboard')->assertOk()->getContent();

        foreach ([
            ['/utility-decide?tab=import', __('home.decide.import')],
            ['/utility-decide?tab=awaiting', __('home.decide.awaiting_split')],
            ['/utility-decide?tab=decide', __('home.decide.unallocated')],
        ] as [$url, $label]) {
            $this->assertMatchesRegularExpression('#<a class="home-row" href="'.preg_quote($url, '#').'"><span>'.preg_quote($label, '#').'</span>#', $html, $label);
        }
    }

    public function test_other_pages_link_to_the_new_page(): void
    {
        $this->awaitingBill();
        $bill = PaidUtilityBill::query()->where('reference', (string) $this->ref)->sole();

        $this->get("/utility-accounts/{$bill->utility_account_id}/movements")->assertOk()->assertSee('href="/utility-decide?tab=awaiting"', false);
        $this->get("/utility-bills/{$bill->id}/split")->assertOk()->assertSee('href="/utility-decide?tab=awaiting"', false);
        $this->post("/utility-bills/{$bill->id}/split", ['amounts' => [$this->flat->id => '70', Property::query()->where('number', 102)->value('id') => '0']])
            ->assertRedirect('/utility-decide?tab=awaiting');
        $issue = $this->importIssue();
        $this->get('/utility-imports/'.$issue->import_batch_id)->assertOk()->assertSee('href="/utility-decide?tab=import"', false);
        $this->vacantBill();
        $this->get("/properties/{$this->flat->id}")->assertOk()->assertSee('href="/utility-decide?tab=decide"', false);
    }
}
