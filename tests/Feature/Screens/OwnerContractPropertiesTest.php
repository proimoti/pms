<?php

namespace Tests\Feature\Screens;

use App\Enums\OwnerContractType;
use App\Enums\PaymentMethod;
use App\Models\Owner;
use App\Models\OwnerContract;
use App\Models\Property;
use App\Services\OwnerContractService;
use Carbon\CarbonImmutable;

/**
 * Първи списък с промени по екраните (05.12.2026), стъпка 6: картата на договор за управление.
 *
 * - „Имоти“: по един ред на имот с текущите данни (сума, от, основание); при
 *   клик се разгъва историята на имота (хармоника). Махнатите имоти са най-долу, свити.
 * - „Анекси“: нова колона „Сума / %“: при фиксиран и преотдаване – сборът на
 *   сумите към собственика по анекса; при „Представител, %“ – процентът.
 *
 * Само измислени данни.
 */
class OwnerContractPropertiesTest extends ScreenTestCase
{
    /** @var array<int, Property> */
    private array $p = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-06 12:00:00'));
        foreach ([501, 502, 503, 504] as $number) {
            $this->p[$number] = $this->record(Property::class, ['number' => $number]);
        }
    }

    private function contract(OwnerContractType $type, array $lines): OwnerContract
    {
        return app(OwnerContractService::class)->create([
            'company_id' => $this->company->id, 'type' => $type,
            'owner_id' => $this->record(Owner::class, ['name' => 'Собственик Измислен'])->id,
            'signed_on' => '2026-01-01', 'payment_method' => PaymentMethod::Cash,
            'lines' => $lines,
        ] + ($type === OwnerContractType::RepresentativePercent ? ['commission_percent' => '10'] : []));
    }

    private function annex(OwnerContract $contract, int $number, string $signed, string $from, array $lines = [], array $extra = []): void
    {
        app(OwnerContractService::class)->applyAnnex($contract->fresh(), array_merge([
            'number' => $number, 'signed_on' => $signed, 'note' => null, 'from' => $from,
            'commission_percent' => null, 'payee' => null, 'end_on' => null,
            'lines' => array_map(fn ($line) => $line + ['from' => null, 'fixed_amount' => null], $lines),
        ], $extra));
    }

    /**
     * Фиксиран: 501 (300), 502 (200), 503 (100) от 01.01.2026.
     * Анекс 1 от 01.06.2026: 501 → 350, 503 махнат. Анекс 2 от 01.09.2026: 504 добавен (150), 502 → 250.
     * Анекс 3 от 01.01.2027 (бъдещ): 501 → 400.
     */
    private function fixedWithHistory(): OwnerContract
    {
        $contract = $this->contract(OwnerContractType::RepresentativeFixed, [
            ['property_id' => $this->p[501]->id, 'fixed_amount' => '300'],
            ['property_id' => $this->p[502]->id, 'fixed_amount' => '200'],
            ['property_id' => $this->p[503]->id, 'fixed_amount' => '100'],
        ]);
        $this->annex($contract, 1, '2026-05-20', '2026-06-01', [
            ['action' => 'amount', 'property_id' => $this->p[501]->id, 'fixed_amount' => '350'],
            ['action' => 'remove', 'property_id' => $this->p[503]->id],
        ]);
        $this->annex($contract, 2, '2026-08-20', '2026-09-01', [
            ['action' => 'add', 'property_id' => $this->p[504]->id, 'fixed_amount' => '150'],
            ['action' => 'amount', 'property_id' => $this->p[502]->id, 'fixed_amount' => '250'],
        ]);
        $this->annex($contract, 3, '2026-11-20', '2027-01-01', [
            ['action' => 'amount', 'property_id' => $this->p[501]->id, 'fixed_amount' => '400'],
        ]);

        return $contract;
    }

    /** @return array<int, array{state: string, open: bool, summary: string, body: string}> номер на имот → ред */
    private function propertyRows(string $html): array
    {
        $start = strpos($html, '<div class="accordion-list" id="contract-properties">');
        $this->assertNotFalse($start, 'Имотите са в хармоника.');
        $end = strpos($html, '<h2>', $start);
        preg_match_all('#<details class="accordion state-([a-z]+)" id="property-(\d+)"( open)?\s*>\s*<summary>(.*?)</summary>\s*<div class="acc-body">(.*?)</div>\s*</details>#s', substr($html, $start, $end - $start), $m, PREG_SET_ORDER);
        $byId = collect($this->p)->mapWithKeys(fn (Property $p, $number) => [$p->id => $number]);
        $rows = [];
        foreach ($m as $row) {
            $rows[$byId[(int) $row[2]]] = [
                'state' => $row[1], 'open' => $row[3] !== '',
                'summary' => trim(preg_replace('/\s+/u', ' ', strip_tags($row[4]))),
                'body' => $row[5],
            ];
        }

        return $rows;
    }

    /** Редовете в историята на имота: [[от, до, сума, основание], ...]. */
    private function history(string $body): array
    {
        preg_match_all('#<tr>\s*(<td.*?)</tr>#s', $body, $rows);

        return array_map(function ($row) {
            preg_match_all('#<td[^>]*>(.*?)</td>#s', $row, $cells);

            return array_map(fn ($cell) => trim(preg_replace('/\s+/u', ' ', strip_tags($cell))), $cells[1]);
        }, $rows[1]);
    }

    public function test_one_row_per_property_with_the_current_data_and_removed_ones_last(): void
    {
        $contract = $this->fixedWithHistory();
        $this->actingAs($this->staff());

        $rows = $this->propertyRows($this->get("/owner-contracts/{$contract->id}")->assertOk()->getContent());

        // По един ред на имот; махнатият (503) е най-долу.
        $this->assertSame([501, 502, 504, 503], array_keys($rows));
        // Всички са свити.
        $this->assertSame([false, false, false, false], array_column($rows, 'open'));

        // Текущите данни: сума, от, основание (бъдещият вариант на 501 е само в историята).
        $this->assertStringContainsString('№ 501', $rows[501]['summary']);
        $this->assertStringContainsString('350,00', $rows[501]['summary']);
        $this->assertStringContainsString('от 01.06.2026', $rows[501]['summary']);
        $this->assertStringContainsString('Анекс № 1', $rows[501]['summary']);
        $this->assertStringNotContainsString('400,00', $rows[501]['summary']);
        $this->assertStringContainsString('250,00', $rows[502]['summary']);
        $this->assertStringContainsString('Анекс № 2', $rows[502]['summary']);
        $this->assertStringContainsString('150,00', $rows[504]['summary']);
        $this->assertStringContainsString('от 01.09.2026', $rows[504]['summary']);
        $this->assertSame('ok', $rows[501]['state']);

        // Махнатият: сив, с датата и анекса, без сума отгоре.
        $this->assertSame('off', $rows[503]['state']);
        $this->assertStringContainsString('Махнат от 01.06.2026 (Анекс № 1)', $rows[503]['summary']);
        $this->assertStringNotContainsString('100,00', $rows[503]['summary']);
    }

    public function test_a_click_shows_the_history_of_the_property(): void
    {
        $contract = $this->fixedWithHistory();
        $this->actingAs($this->staff());
        $rows = $this->propertyRows($this->get("/owner-contracts/{$contract->id}")->getContent());

        $this->assertSame([
            ['01.01.2026', '01.06.2026', '300,00', 'Договор'],
            ['01.06.2026', '01.01.2027', '350,00', 'Анекс № 1'],
            ['01.01.2027', '—', '400,00', 'Анекс № 3'],
        ], $this->history($rows[501]['body']));
        $this->assertSame([
            ['01.01.2026', '01.06.2026 (махнат с анекс № 1)', '100,00', 'Договор'],
        ], $this->history($rows[503]['body']));
    }

    public function test_percent_contract_rows_have_no_amount(): void
    {
        $contract = $this->contract(OwnerContractType::RepresentativePercent, [['property_id' => $this->p[501]->id], ['property_id' => $this->p[502]->id]]);
        // Имот, който влиза чак от 01.01.2027: показва бъдещите си данни, не е „махнат“.
        $this->annex($contract, 1, '2026-11-20', '2027-01-01', [['action' => 'add', 'property_id' => $this->p[503]->id]]);
        $this->actingAs($this->staff());

        $html = $this->get("/owner-contracts/{$contract->id}")->getContent();
        $rows = $this->propertyRows($html);
        $this->assertSame([501, 502, 503], array_keys($rows));
        $this->assertSame('ok', $rows[503]['state']);
        $this->assertStringContainsString('от 01.01.2027 · Анекс № 1', $rows[503]['summary']);
        $this->assertStringContainsString('от 01.01.2026', $rows[501]['summary']);
        $this->assertStringContainsString('Договор', $rows[501]['summary']);
        $this->assertSame([['01.01.2026', '—', 'Договор']], $this->history($rows[501]['body']));
    }

    public function test_annexes_have_the_amount_or_percent_column(): void
    {
        $fixed = $this->fixedWithHistory();
        $percent = $this->contract(OwnerContractType::RepresentativePercent, [['property_id' => $this->record(Property::class)->id]]);
        $this->annex($percent, 1, '2026-05-20', '2026-06-01', [], ['commission_percent' => '12']);
        // Анекс без процент (само добавя имот): „—“.
        $this->annex($percent, 2, '2026-07-20', '2026-08-01', [['action' => 'add', 'property_id' => $this->record(Property::class)->id]]);
        $this->actingAs($this->staff());

        $annexes = function (OwnerContract $contract) {
            $html = $this->get("/owner-contracts/{$contract->id}")->getContent();
            $start = strpos($html, '<h2>'.__('contracts.screens.sections.annexes').'</h2>');
            preg_match('#<table>(.*?)</table>#s', substr($html, $start), $table);
            preg_match_all('#<th[^>]*>(.*?)</th>#s', $table[1], $head);
            $this->assertSame(['№', 'Дата', 'Сума / %', 'Бележка'], array_map(fn ($h) => trim(strip_tags($h)), $head[1]));

            return array_map(fn ($row) => [$row[0], $row[2]], $this->history($table[1]));
        };

        // Фиксиран: сборът на сумите по анекса (махането не носи сума).
        $this->assertSame([['Анекс № 1', '350,00'], ['Анекс № 2', '400,00'], ['Анекс № 3', '400,00']], $annexes($fixed));
        // Представител, %: процентът от анекса; анекс без процент – „—“.
        $this->assertSame([['Анекс № 1', '12,00 %'], ['Анекс № 2', '—']], $annexes($percent));
    }
}
