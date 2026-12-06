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
 * Първи списък с промени по екраните (05.12.2026), стъпка 5: горният блок на
 * двете карти на договор.
 *
 * - състоянието е цветният надпис от списъка;
 * - нов 4-и ред „Текущ наем“ (наем) / „Текущ наем / комисиона“ (управление):
 *   наемът за всички имоти; при „Представител, %“ сегашният процент; при
 *   фиксиран и преотдаване сумата към собственика за всички имоти; при
 *   „Собствен“ „—“; предстоящ договор показва сумата от началото си;
 *   прекратен, архивиран и „Без имот“ — „—“;
 * - две колони: редове 1–4 вляво, 5–8 вдясно.
 *
 * Само измислени данни.
 */
class ContractCardTopTest extends ScreenTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-06 12:00:00'));
    }

    private function lease(array $rents, array $header = [], ?string $start = null): LeaseContract
    {
        return app(LeaseContractService::class)->create(array_merge([
            'company_id' => $this->company->id,
            'tenant_id' => $this->record(Tenant::class, ['name' => 'Наемател Измислен'])->id,
            'signed_on' => '2026-01-10',
            'lines' => array_map(fn ($rent) => ['property_id' => $this->record(Property::class)->id, 'rent' => $rent, 'deposit' => '0']
                + ($start ? ['start_on' => $start] : []), $rents),
        ], $header));
    }

    private function management(OwnerContractType $type, array $amounts = [null], array $header = [], ?string $start = null): OwnerContract
    {
        return app(OwnerContractService::class)->create(array_merge([
            'company_id' => $this->company->id, 'type' => $type,
            'owner_id' => $type === OwnerContractType::Own ? null : $this->record(Owner::class, ['name' => 'Собственик Измислен'])->id,
            'signed_on' => '2026-01-01', 'payment_method' => PaymentMethod::Cash,
            'lines' => array_map(fn ($amount) => ['property_id' => $this->record(Property::class)->id]
                + ($amount !== null ? ['fixed_amount' => $amount] : []) + ($start ? ['start_on' => $start] : []), $amounts),
        ], $type === OwnerContractType::RepresentativePercent ? ['commission_percent' => '12.5'] : [], $header));
    }

    /** Горният блок: [лява колона, дясна колона], всяка като [надпис => стойност]. */
    private function top(string $url): array
    {
        $html = $this->get($url)->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<div class="card-top">\s*<dl>(.*?)</dl>\s*<dl>(.*?)</dl>\s*</div>#s', $html, $m), 'Горният блок е в две колони.');

        return [$this->pairs($m[1]), $this->pairs($m[2])];
    }

    private function pairs(string $dl): array
    {
        preg_match_all('#<dt>(.*?)</dt>\s*<dd[^>]*>(.*?)</dd>#s', $dl, $m, PREG_SET_ORDER);
        $pairs = [];
        foreach ($m as $pair) {
            $pairs[trim(strip_tags($pair[1]))] = trim(preg_replace('/\s+/u', ' ', $pair[2]));
        }

        return $pairs;
    }

    private function value(array $column, string $label): string
    {
        $this->assertArrayHasKey($label, $column);

        return trim(strip_tags($column[$label]));
    }

    public function test_lease_card_has_two_columns_with_the_current_rent_fourth(): void
    {
        $lease = $this->lease(['600', '400.50'], ['end_on' => '2027-12-31', 'note' => 'Бележка измислена']);
        $this->actingAs($this->staff());

        [$left, $right] = $this->top("/lease-contracts/{$lease->id}");
        $this->assertSame(['Състояние', 'Дължи по този договор', 'Наемател', 'Текущ наем'], array_keys($left));
        $this->assertSame(['Дата на договора', 'Срок', 'Дата на прекратяване', 'Бележка'], array_keys($right));
        $this->assertSame('<span class="badge cs-active">Действа</span>', $left['Състояние']);
        $this->assertSame('1 000,50', $this->value($left, 'Текущ наем'), 'наемът за всички имоти');
        $this->assertSame('31.12.2027', $this->value($right, 'Срок'));
    }

    public function test_lease_rent_by_state(): void
    {
        $upcoming = $this->lease(['700'], ['signed_on' => '2026-12-01'], '2027-01-01');
        $terminated = $this->lease(['800']);
        $terminated->update(['terminated_on' => '2026-11-01']);
        $empty = $this->lease(['900']);
        DB::table('lease_contract_lines')->where('lease_contract_id', $empty->id)->update(['valid_to' => '2026-10-01']);
        $archived = $this->lease(['950']);
        $archived->archive();
        $terminating = $this->lease(['300'], ['end_on' => '2026-11-30']);
        $terminating->update(['terminated_on' => '2026-12-31']);
        $this->actingAs($this->staff());

        $card = fn ($c) => $this->top("/lease-contracts/{$c->id}")[0];
        // Предстоящ: сумата от началото му.
        $this->assertSame('<span class="badge cs-upcoming">Предстои</span>', $card($upcoming)['Състояние']);
        $this->assertSame('700,00', $this->value($card($upcoming), 'Текущ наем'));
        // Прекратен, „Без имот“ и архивиран: „—“.
        $this->assertSame('—', $this->value($card($terminated), 'Текущ наем'));
        $this->assertSame('<span class="badge cs-empty">Без имот</span>', $card($empty)['Състояние']);
        $this->assertSame('—', $this->value($card($empty), 'Текущ наем'));
        $this->assertSame('—', $this->value($card($archived), 'Текущ наем'));
        // Прекратява се (и изтекъл срок): още действа, наемът е сегашният.
        $this->assertSame('<span class="badge cs-terminating">Прекратява се на 31.12.2026</span>', $card($terminating)['Състояние']);
        $this->assertSame('300,00', $this->value($card($terminating), 'Текущ наем'));
    }

    public function test_lease_rent_follows_an_annex(): void
    {
        $lease = $this->lease(['600']);
        $line = DB::table('lease_contract_lines')->where('lease_contract_id', $lease->id)->first();
        // Нов наем от 01.12.2026 (вариант с история), след това бъдещ от 01.02.2027.
        DB::table('lease_contract_lines')->where('id', $line->id)->update(['valid_to' => '2026-12-01']);
        foreach ([['2026-12-01', '2027-02-01', '650'], ['2027-02-01', null, '700']] as [$from, $to, $rent]) {
            DB::table('lease_contract_lines')->insert(array_merge((array) $line, ['id' => null, 'valid_from' => $from, 'valid_to' => $to, 'rent' => $rent]));
        }
        $this->actingAs($this->staff());

        $this->assertSame('650,00', $this->value($this->top("/lease-contracts/{$lease->id}")[0], 'Текущ наем'), 'сегашният вариант, не бъдещият');
    }

    public function test_owner_card_has_two_columns_with_the_current_terms_fourth(): void
    {
        $percent = $this->management(OwnerContractType::RepresentativePercent);
        $this->actingAs($this->staff());

        [$left, $right] = $this->top("/owner-contracts/{$percent->id}");
        $this->assertSame(['Състояние', 'Тип', 'Собственик', 'Текущ наем / комисиона'], array_keys($left));
        $this->assertSame(['Дата на договора', 'Срок', 'Дата на прекратяване', 'Бележка'], array_keys($right));
        $this->assertSame('<span class="badge cs-active">Действа</span>', $left['Състояние']);
        $this->assertSame('12,50 %', $this->value($left, 'Текущ наем / комисиона'));
    }

    public function test_owner_terms_by_type_and_state(): void
    {
        $fixed = $this->management(OwnerContractType::RepresentativeFixed, ['300', '200.25']);
        $subFl = $this->management(OwnerContractType::SubleaseIndividual, ['410']);
        $subUl = $this->management(OwnerContractType::SubleaseLegal, ['520']);
        $own = $this->management(OwnerContractType::Own);
        $upcoming = $this->management(OwnerContractType::RepresentativeFixed, ['630'], ['signed_on' => '2026-12-01'], '2027-01-01');
        $upcomingPercent = $this->management(OwnerContractType::RepresentativePercent, [null], ['signed_on' => '2026-12-01'], '2027-01-01');
        $terminated = $this->management(OwnerContractType::RepresentativeFixed, ['740']);
        $terminated->update(['terminated_on' => '2026-11-01']);
        $empty = $this->management(OwnerContractType::RepresentativePercent);
        DB::table('owner_contract_lines')->where('owner_contract_id', $empty->id)->update(['valid_to' => '2026-10-01']);
        $this->actingAs($this->staff());

        $terms = fn ($c) => $this->value($this->top("/owner-contracts/{$c->id}")[0], 'Текущ наем / комисиона');
        $this->assertSame('500,25', $terms($fixed), 'фиксиран: сумата към собственика за всички имоти');
        $this->assertSame('410,00', $terms($subFl));
        $this->assertSame('520,00', $terms($subUl));
        $this->assertSame('—', $terms($own));
        $this->assertSame('630,00', $terms($upcoming), 'предстоящ: от началото му');
        $this->assertSame('12,50 %', $terms($upcomingPercent));
        $this->assertSame('—', $terms($terminated));
        $this->assertSame('—', $terms($empty));
    }

    public function test_owner_percent_follows_an_annex(): void
    {
        $contract = $this->management(OwnerContractType::RepresentativePercent);
        $first = DB::table('owner_contract_commissions')->where('owner_contract_id', $contract->id)->first();
        DB::table('owner_contract_commissions')->where('id', $first->id)->update(['valid_to' => '2026-12-01']);
        foreach ([['2026-12-01', '2027-03-01', '15'], ['2027-03-01', null, '20']] as [$from, $to, $percent]) {
            DB::table('owner_contract_commissions')->insert(array_merge((array) $first, ['id' => null, 'valid_from' => $from, 'valid_to' => $to, 'percent' => $percent]));
        }
        $this->actingAs($this->staff());

        $this->assertSame('15,00 %', $this->value($this->top("/owner-contracts/{$contract->id}")[0], 'Текущ наем / комисиона'));
    }

    public function test_the_two_columns_fold_into_one_on_a_phone(): void
    {
        $this->actingAs($this->staff());
        $css = $this->get('/dashboard')->getContent();

        $this->assertStringContainsString('.card-top { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr));', $css);
        $this->assertMatchesRegularExpression('#@media \(max-width: [0-9]+px\) \{[^\n]*\.card-top \{ grid-template-columns: 1fr; \}#', $css);
    }
}
