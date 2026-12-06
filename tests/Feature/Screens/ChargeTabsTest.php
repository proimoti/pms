<?php

namespace Tests\Feature\Screens;

use App\Enums\OwnerContractType;
use App\Enums\PaymentMethod;
use App\Models\Owner;
use App\Models\Property;
use App\Models\Tenant;
use App\Services\LeaseContractService;
use App\Services\OwnerContractService;

/**
 * Първи списък с промени по екраните (05.12.2026), стъпка 7: „Начисления“.
 *
 * След генериране секциите са табове с броя в скоби: „Към наемателите“,
 * „Към собствениците“, „Свободни имоти“ и „За решение“ (само ако има).
 * Предупрежденията остават над табовете. Преди генериране екранът е като досега.
 * Сумите не се пипат. Само измислени данни.
 */
class ChargeTabsTest extends ScreenTestCase
{
    /** Имот с договор за управление 10% и наем 600 €. */
    private function rented(string $tenant): void
    {
        $property = $this->record(Property::class);
        app(OwnerContractService::class)->create([
            'company_id' => $this->company->id, 'type' => OwnerContractType::RepresentativePercent,
            'owner_id' => $this->record(Owner::class, ['name' => 'Собственик '.$tenant])->id,
            'signed_on' => '2026-01-01', 'commission_percent' => '10', 'payment_method' => PaymentMethod::Cash,
            'lines' => [['property_id' => $property->id]],
        ]);
        app(LeaseContractService::class)->create([
            'company_id' => $this->company->id,
            'tenant_id' => $this->record(Tenant::class, ['name' => $tenant])->id,
            'signed_on' => '2026-01-10',
            'lines' => [['property_id' => $property->id, 'rent' => '600', 'deposit' => '0']],
        ]);
    }

    /** Имот под управление без наемател: свободен. */
    private function free(): void
    {
        app(OwnerContractService::class)->create([
            'company_id' => $this->company->id, 'type' => OwnerContractType::Own,
            'signed_on' => '2026-01-01', 'lines' => [['property_id' => $this->record(Property::class)->id]],
        ]);
    }

    /** Наем от началото на годината, а управлението започва чак на 05.12.2026: „За решение“. */
    private function forDecision(): void
    {
        $property = $this->record(Property::class);
        app(OwnerContractService::class)->create([
            'company_id' => $this->company->id, 'type' => OwnerContractType::RepresentativePercent,
            'owner_id' => $this->record(Owner::class)->id, 'signed_on' => '2026-12-05', 'commission_percent' => '10',
            'payment_method' => PaymentMethod::Cash, 'lines' => [['property_id' => $property->id]],
        ]);
        app(LeaseContractService::class)->create([
            'company_id' => $this->company->id, 'tenant_id' => $this->record(Tenant::class, ['name' => 'Чакащ Измислен'])->id,
            'signed_on' => '2026-01-10', 'lines' => [['property_id' => $property->id, 'rent' => '600']],
        ]);
    }

    private function generated(): void
    {
        $this->post('/charges/generate', ['month' => '2026-12'])->assertRedirect('/charges?month=2026-12');
    }

    /** @return array<string, string> таб → надпис */
    private function tabs(string $html): array
    {
        $this->assertSame(1, preg_match('#<div class="tab-bar" role="tablist" data-tabs>(.*?)</div>#s', $html, $bar), 'Има табове.');
        preg_match_all('#<button type="button" role="tab" data-tab="([a-z-]+)" aria-selected="(true|false)">(.*?)</button>#su', $bar[1], $m, PREG_SET_ORDER);
        $tabs = [];
        foreach ($m as $tab) {
            $tabs[$tab[1]] = trim(strip_tags($tab[3])).($tab[2] === 'true' ? ' *' : '');
        }

        return $tabs;
    }

    /** Съдържанието на таба. */
    private function panel(string $html, string $tab): string
    {
        $this->assertSame(1, preg_match('#<section class="tab-panel" data-tab-panel="'.$tab.'"( hidden)?>(.*?)</section><!-- /'.$tab.' -->#s', $html, $m), "Няма таб {$tab}.");

        return ($m[1] !== '' ? 'HIDDEN' : '').$m[2];
    }

    public function test_after_generating_the_sections_are_tabs_with_counts(): void
    {
        $this->rented('Петър Измислен');
        $this->rented('Мария Измислена');
        $this->free();
        $this->actingAs($this->staff());
        $this->generated();

        $html = $this->get('/charges?month=2026-12')->assertOk()->getContent();
        $tabs = $this->tabs($html);
        $owners = substr_count($this->panel($html, 'owners'), '<details class="accordion');
        $this->assertSame([
            'tenants' => 'Към наемателите (2) *',
            'owners' => 'Към собствениците ('.$owners.')',
            'free' => 'Свободни имоти (1)',
        ], $tabs, 'без „За решение“, когато няма');
        $this->assertSame(2, $owners);

        // Първият таб е отворен, другите са скрити.
        $this->assertStringStartsNotWith('HIDDEN', $this->panel($html, 'tenants'));
        $this->assertStringStartsWith('HIDDEN', $this->panel($html, 'owners'));
        $this->assertStringStartsWith('HIDDEN', $this->panel($html, 'free'));
        // Съдържанието е в табовете.
        $this->assertSame(2, substr_count($this->panel($html, 'tenants'), '<details class="accordion'));
        $this->assertStringContainsString('Петър Измислен', $this->panel($html, 'tenants'));
        $this->assertStringContainsString('id="free-properties"', $this->panel($html, 'free'));
    }

    public function test_for_decision_tab_appears_when_there_is_something(): void
    {
        $this->rented('Петър Измислен');
        $this->forDecision();
        $this->actingAs($this->staff());
        $this->generated();

        $html = $this->get('/charges?month=2026-12')->getContent();
        $tabs = $this->tabs($html);
        // „За решение“ е първи (най-вляво) и е отворен по подразбиране (06.12.2026).
        $this->assertSame(['decision', 'tenants', 'owners', 'free'], array_keys($tabs));
        $this->assertStringEndsWith(' *', $tabs['decision']);
        $this->assertStringEndsNotWith(' *', $tabs['tenants']);
        $this->assertStringStartsNotWith('HIDDEN', $this->panel($html, 'decision'));
        $this->assertStringStartsWith('HIDDEN', $this->panel($html, 'tenants'));
        $decision = $this->panel($html, 'decision');
        $rows = preg_match_all('#<tbody>.*?</tbody>#s', $decision, $bodies) ? array_sum(array_map(fn ($b) => substr_count($b, '<tr'), $bodies[0])) : 0;
        $this->assertSame('За решение ('.$rows.') *', $tabs['decision']);
        $this->assertGreaterThanOrEqual(1, $rows);
        $this->assertStringContainsString('id="for-decision"', $decision);
        $this->assertStringContainsString('Чакащ Измислен', $decision);
    }

    public function test_warnings_and_the_search_stay_above_the_tabs(): void
    {
        $this->rented('Петър Измислен');
        $this->forDecision();
        $this->actingAs($this->staff());
        $this->generated();

        $html = $this->get('/charges?month=2026-12')->getContent();
        $bar = strpos($html, 'data-tabs>');
        $this->assertNotFalse(strpos($html, 'class="warning"'));
        $this->assertLessThan($bar, strpos($html, 'class="warning"'));
        $this->assertLessThan($bar, strpos($html, 'data-live-search'));
        // Връзката от предупреждението води към реда в таба (скриптът отваря таба).
        $this->assertStringContainsString('href="#for-decision"', $html);
    }

    public function test_counts_follow_the_search(): void
    {
        $this->rented('Петър Измислен');
        $this->rented('Мария Измислена');
        $this->actingAs($this->staff());
        $this->generated();

        $tabs = $this->tabs($this->get('/charges?month=2026-12&q=Петър')->getContent());
        $this->assertSame('Към наемателите (1) *', $tabs['tenants']);
    }

    public function test_before_generating_there_are_no_tabs(): void
    {
        $this->rented('Петър Измислен');
        $this->actingAs($this->staff());

        $html = $this->get('/charges?month=2026-12')->assertOk()->getContent();
        $this->assertStringNotContainsString('<div class="tab-bar"', $html);
        $this->assertStringNotContainsString(' hidden>', $html);
        $this->assertStringContainsString('<h2>'.__('charges.screens.to_tenants').'</h2>', $html);
        $this->assertStringContainsString('id="free-properties"', $html);
    }

    public function test_the_tab_script(): void
    {
        $this->actingAs($this->staff());
        $html = $this->get('/charges?month=2026-12')->getContent();

        // Клик сменя таба; връзка към ред (#lease-12, #for-decision) отваря таба му;
        // след търсене, докато се пише, остава избраният таб.
        $this->assertStringContainsString("event.target.closest('[data-tabs] [data-tab]')", $html);
        $this->assertStringContainsString("target.closest('[data-tab-panel]')", $html);
        $this->assertMatchesRegularExpression('#history\.replaceState\(null, \'\', url\);\s*applyTabs\(\);#', $html);
        $this->assertStringContainsString('.tab-panel[hidden] { display: none; }', $html);
    }
}
