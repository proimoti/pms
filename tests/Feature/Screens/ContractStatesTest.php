<?php

namespace Tests\Feature\Screens;

use App\Enums\OwnerContractType;
use App\Enums\PaymentMethod;
use App\Models\LeaseContract;
use App\Models\Owner;
use App\Models\OwnerContract;
use App\Models\Property;
use App\Models\Tenant;
use App\Services\LeaseContractService;
use App\Services\OwnerContractService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Първи списък с промени по екраните (05.12.2026), стъпка 4: състоянията на договорите.
 *
 * Превключвател „Действащи · Предстоящи · Прекратени · Всички · Архивирани“,
 * по подразбиране „Действащи“; „Всички“ е без архивираните. Цветни надписи:
 *
 *   Действа                      → Действащи, зелен
 *   Изтекъл срок                 → Действащи, оранжев
 *   Без имот (и без нито един)   → Действащи, жълт
 *   Прекратява се на дд.мм.гггг  → Действащи, зелен с дата
 *   Предстои                     → Предстоящи, син
 *   Прекратен                    → Прекратени, сив
 *   Архивиран                    → Архивирани, тъмносив
 *
 * Важи и за договорите за наем, и за договорите за управление. Само измислени данни.
 */
class ContractStatesTest extends ScreenTestCase
{
    private const SHOWS = ['active' => 'Действащи', 'upcoming' => 'Предстоящи', 'terminated' => 'Прекратени', 'all' => 'Всички', 'archived' => 'Архивирани'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-06 12:00:00'));
    }

    private function lease(array $line = [], array $header = []): LeaseContract
    {
        return app(LeaseContractService::class)->create(array_merge([
            'company_id' => $this->company->id,
            'tenant_id' => $this->record(Tenant::class, ['name' => 'Наемател Измислен'])->id,
            'signed_on' => '2026-01-10',
            'lines' => [['property_id' => $this->record(Property::class)->id, 'rent' => '600', 'deposit' => '0'] + $line],
        ], $header));
    }

    private function management(array $line = [], array $header = []): OwnerContract
    {
        return app(OwnerContractService::class)->create(array_merge([
            'company_id' => $this->company->id, 'type' => OwnerContractType::RepresentativePercent,
            'owner_id' => $this->record(Owner::class, ['name' => 'Собственик Измислен'])->id,
            'signed_on' => '2026-01-01', 'commission_percent' => '10', 'payment_method' => PaymentMethod::Cash,
            'lines' => [['property_id' => $this->record(Property::class)->id] + $line],
        ], $header));
    }

    /** По един договор от всяко състояние. @return array<string, LeaseContract|OwnerContract> */
    private function oneOfEach(callable $make, string $table, string $key): array
    {
        $contracts = [
            'active' => $make(),
            'expired' => $make([], ['end_on' => '2026-11-30']),
            'empty' => $make(),
            'no_lines' => $make(),
            'terminating' => $make(),
            'upcoming' => $make(['start_on' => '2027-01-01'], ['signed_on' => '2026-12-01']),
            'terminated' => $make(),
            'archived' => $make(),
            // Без имот, но с друго състояние: то е с предимство (06.12.2026).
            'terminated_no_lines' => $make(),
            'archived_no_lines' => $make(),
            'upcoming_no_lines' => $make(['start_on' => '2027-01-01'], ['signed_on' => '2026-12-20']),
            // Без имот и с бъдещо прекратяване: „Без имот“ е преди „Прекратява се“.
            'terminating_no_lines' => $make(),
            // Прекратен и после архивиран: само в „Архивирани“.
            'archived_terminated' => $make(),
            // Срокът свършва днес: още не е изтекъл.
            'ends_today' => $make([], ['end_on' => '2026-12-06']),
        ];
        // Имотът е махнат от договора (редът е затворен); при другия няма нито един ред.
        DB::table($table)->where($key, $contracts['empty']->id)->update(['valid_to' => '2026-10-01']);
        DB::table($table)->where($key, $contracts['no_lines']->id)->delete();
        $contracts['terminating']->update(['terminated_on' => '2026-12-31']);
        $contracts['terminated']->update(['terminated_on' => '2026-11-01']);
        $contracts['archived']->archive();
        $contracts['terminated_no_lines']->update(['terminated_on' => '2026-11-01']);
        $contracts['archived_no_lines']->archive();
        $contracts['terminating_no_lines']->update(['terminated_on' => '2026-12-31']);
        $contracts['archived_terminated']->update(['terminated_on' => '2026-11-01']);
        $contracts['archived_terminated']->archive();
        foreach (['terminated_no_lines', 'archived_no_lines', 'upcoming_no_lines', 'terminating_no_lines'] as $state) {
            DB::table($table)->where($key, $contracts[$state]->id)->delete();
        }

        return $contracts;
    }

    private function row(string $section, $contract): string
    {
        return 'data-href="/'.$section.'/'.$contract->id.'"';
    }

    /** Кои от договорите са в списъка. */
    private function listed(string $url, string $section, array $contracts): array
    {
        $html = $this->get($url)->assertOk()->getContent();

        return array_keys(array_filter($contracts, fn ($c) => str_contains($html, $this->row($section, $c))));
    }

    private function checkSection(string $section, array $contracts): void
    {
        $this->assertSame(['active', 'expired', 'empty', 'no_lines', 'terminating', 'terminating_no_lines', 'ends_today'], $this->listed("/{$section}", $section, $contracts), 'по подразбиране: действащите');
        $this->assertSame(['active', 'expired', 'empty', 'no_lines', 'terminating', 'terminating_no_lines', 'ends_today'], $this->listed("/{$section}?show=active", $section, $contracts));
        $this->assertSame(['upcoming', 'upcoming_no_lines'], $this->listed("/{$section}?show=upcoming", $section, $contracts));
        $this->assertSame(['terminated', 'terminated_no_lines'], $this->listed("/{$section}?show=terminated", $section, $contracts));
        $this->assertSame(['active', 'expired', 'empty', 'no_lines', 'terminating', 'upcoming', 'terminated', 'terminated_no_lines', 'upcoming_no_lines', 'terminating_no_lines', 'ends_today'], $this->listed("/{$section}?show=all", $section, $contracts), 'всички, без архивираните');
        $this->assertSame(['archived', 'archived_no_lines', 'archived_terminated'], $this->listed("/{$section}?show=archived", $section, $contracts));

        // Надписите, всеки с цвета си.
        $labels = [
            'active' => '<span class="badge cs-active">Действа</span>',
            'expired' => '<span class="badge cs-expired">Изтекъл срок</span>',
            'empty' => '<span class="badge cs-empty">Без имот</span>',
            'no_lines' => '<span class="badge cs-empty">Без имот</span>',
            'terminating' => '<span class="badge cs-terminating">Прекратява се на 31.12.2026</span>',
            'upcoming' => '<span class="badge cs-upcoming">Предстои</span>',
            'terminated' => '<span class="badge cs-terminated">Прекратен</span>',
            'archived' => '<span class="badge cs-archived">Архивиран</span>',
            'terminated_no_lines' => '<span class="badge cs-terminated">Прекратен</span>',
            'archived_no_lines' => '<span class="badge cs-archived">Архивиран</span>',
            'upcoming_no_lines' => '<span class="badge cs-upcoming">Предстои</span>',
            'terminating_no_lines' => '<span class="badge cs-empty">Без имот</span>',
            'archived_terminated' => '<span class="badge cs-archived">Архивиран</span>',
            'ends_today' => '<span class="badge cs-active">Действа</span>',
        ];
        $all = $this->get("/{$section}?show=all")->getContent().$this->get("/{$section}?show=archived")->getContent();
        foreach ($labels as $state => $label) {
            $this->assertMatchesRegularExpression('#'.preg_quote($this->row($section, $contracts[$state]), '#').'>(?:(?!</tr>).)*'.preg_quote($label, '#').'#s', $all, "{$section}: {$state}");
        }
    }

    public function test_lease_contracts_switch_and_labels(): void
    {
        $contracts = $this->oneOfEach(fn ($line = [], $header = []) => $this->lease($line, $header), 'lease_contract_lines', 'lease_contract_id');
        $this->actingAs($this->staff());

        $this->checkSection('lease-contracts', $contracts);
    }

    public function test_owner_contracts_switch_and_labels(): void
    {
        $contracts = $this->oneOfEach(fn ($line = [], $header = []) => $this->management($line, $header), 'owner_contract_lines', 'owner_contract_id');
        $this->actingAs($this->staff());

        $this->checkSection('owner-contracts', $contracts);
    }

    public function test_the_switch_has_five_buttons_in_order_and_keeps_the_choice_when_searching(): void
    {
        $this->actingAs($this->staff());

        foreach (['lease-contracts', 'owner-contracts'] as $section) {
            $html = $this->get("/{$section}")->assertOk()->getContent();
            preg_match('#<div class="seg">(.*?)</div>#s', $html, $seg);
            $this->assertNotEmpty($seg, $section);
            preg_match_all('#<a href="/'.preg_quote($section, '#').'\?show=([a-z]+)"[^>]*>([^<]+)</a>#u', $seg[1], $m);
            $this->assertSame(array_keys(self::SHOWS), $m[1], $section);
            $this->assertSame(array_values(self::SHOWS), $m[2], $section);
            $this->assertStringContainsString('<a href="/'.$section.'?show=active" aria-current="true">', $seg[1], 'по подразбиране: „Действащи“');

            $this->get("/{$section}?show=upcoming")->assertSee('<input type="hidden" name="show" value="upcoming">', false)
                ->assertSee('<a href="/'.$section.'?show=upcoming" aria-current="true">', false);
            // Непознат избор → „Действащи“.
            $this->get("/{$section}?show=nonsense")->assertSee('<input type="hidden" name="show" value="active">', false);
        }

        // Другите списъци остават с „Всички · Активни · Архивирани“.
        $this->get('/properties')->assertSee('href="/properties?show=active"', false)->assertDontSee('show=upcoming', false);
    }

    public function test_the_colours(): void
    {
        $this->actingAs($this->staff());
        $css = $this->get('/lease-contracts')->getContent();

        foreach (['active', 'expired', 'empty', 'terminating', 'upcoming', 'terminated', 'archived'] as $state) {
            $this->assertMatchesRegularExpression('#\.badge\.cs-'.$state.'[ ,{]#', $css, $state);
        }
        // Зелен, оранжев, жълт, син, сив, тъмносив: различни цветове.
        preg_match_all('#\.badge\.cs-([a-z]+)(?:, \.badge\.cs-([a-z]+))? \{ background: ([^;]+);#', $css, $m, PREG_SET_ORDER);
        $bg = [];
        foreach ($m as $rule) {
            $bg[$rule[1]] = $rule[3];
            if (($rule[2] ?? '') !== '') {
                $bg[$rule[2]] = $rule[3];
            }
        }
        $this->assertSame($bg['active'], $bg['terminating'], 'и двата са зелени');
        $this->assertCount(6, array_unique([$bg['active'], $bg['expired'], $bg['empty'], $bg['upcoming'], $bg['terminated'], $bg['archived']]));
    }

    public function test_the_label_follows_the_date(): void
    {
        $lease = $this->lease([], ['end_on' => '2026-12-31']);
        $this->actingAs($this->staff());

        $this->get('/lease-contracts')->assertSee('<span class="badge cs-active">Действа</span>', false);
        // Срокът минава: остава в „Действащи“, но с „Изтекъл срок“ (като справката за изтекли).
        $this->travelTo(CarbonImmutable::parse('2027-01-01 09:00:00'));
        $this->get('/lease-contracts')->assertSee($this->row('lease-contracts', $lease), false)
            ->assertSee('<span class="badge cs-expired">Изтекъл срок</span>', false);
        // Прекратяване с бъдеща дата: още действа; след датата е в „Прекратени“.
        $lease->update(['terminated_on' => '2027-02-01']);
        $this->get('/lease-contracts')->assertSee('<span class="badge cs-terminating">Прекратява се на 01.02.2027</span>', false);
        $this->travelTo(CarbonImmutable::parse('2027-02-01 09:00:00'));
        $this->get('/lease-contracts')->assertDontSee($this->row('lease-contracts', $lease), false);
        $this->get('/lease-contracts?show=terminated')->assertSee('<span class="badge cs-terminated">Прекратен</span>', false);
    }

    public function test_the_switch_stays_inside_the_company(): void
    {
        $foreign = app(LeaseContractService::class)->create([
            'company_id' => $this->otherCompany->id,
            'tenant_id' => $this->record(Tenant::class, [], $this->otherCompany)->id,
            'signed_on' => '2026-01-10',
            'lines' => [['property_id' => $this->record(Property::class, [], $this->otherCompany)->id, 'rent' => '600', 'deposit' => '0']],
        ]);
        $this->actingAs($this->staff());

        foreach (array_keys(self::SHOWS) as $show) {
            $this->get("/lease-contracts?show={$show}")->assertOk()->assertDontSee($this->row('lease-contracts', $foreign), false);
        }
    }
}
