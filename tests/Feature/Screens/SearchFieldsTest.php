<?php

namespace Tests\Feature\Screens;

use App\Models\Property;

/**
 * Първи списък с промени по екраните (05.12.2026), стъпка 3: търсенето.
 *
 * - в сивия текст на полето пише по какво се търси, според екрана;
 * - търсенето тръгва, докато се пише (около 0,5 сек. след последния знак),
 *   без нов пакет: списъкът под формата се подменя, полето остава.
 *
 * Само измислени данни.
 */
class SearchFieldsTest extends ScreenTestCase
{
    private const HINTS = [
        'properties' => 'Търсене: № имот, град, квартал, улица',
        'owners' => 'Търсене: № собственик, име, телефон, имейл',
        'tenants' => 'Търсене: № наемател, име, ЕИК, телефон, имейл',
        'beneficiaries' => 'Търсене: № бенефициент, име',
        'brokers' => 'Търсене: №, име, телефон, имейл',
        'lease-contracts' => 'Търсене: № договор, наемател, № имот',
        'owner-contracts' => 'Търсене: № договор, собственик, № имот',
        'utility-accounts' => 'Търсене: абонатен №, доставчик, № имот',
        'funds' => 'Търсене: № фонд, име, № имот',
        'providers' => 'Търсене: име на доставчика',
    ];

    public function test_every_list_says_what_it_searches_by_and_searches_while_typing(): void
    {
        $this->actingAs($this->staff(['is_company_admin' => true]));

        foreach (self::HINTS as $section => $hint) {
            $html = $this->get("/{$section}")->assertOk()->getContent();
            $this->assertStringContainsString('<form method="GET" action="/'.$section.'" data-live-search', $html, $section);
            $this->assertStringContainsString('<input type="search" name="q" value="" placeholder="'.e($hint).'" aria-label="'.e($hint).'" data-live', $html, $section);
        }
    }

    public function test_without_the_right_to_contacts_the_hint_has_no_phone_and_email(): void
    {
        $this->actingAs($this->assignedOnlyStaff());

        $this->get('/owners')->assertOk()->assertSee('placeholder="Търсене: № собственик, име"', false)->assertDontSee('телефон, имейл');
        $this->get('/tenants')->assertOk()->assertSee('placeholder="Търсене: № наемател, име, ЕИК"', false)->assertDontSee('телефон, имейл');
    }

    public function test_charges_statements_and_staff_fields(): void
    {
        $this->actingAs($admin = $this->staff(['is_company_admin' => true]));

        $this->get('/charges?month=2026-12')->assertOk()
            ->assertSee('<form method="GET" action="/charges" class="toolbar" data-live-search>', false)
            ->assertSee('placeholder="Търсене: наемател, собственик, № имот"', false)->assertSee('data-live', false);

        $statements = $this->get('/statements?month=12.2026')->assertOk()->getContent();
        $this->assertStringContainsString('data-live-search', $statements);
        $this->assertMatchesRegularExpression('#<input id="tenant" type="search" name="tenant"[^>]*placeholder="Търсене: име на наемател"[^>]*data-live#u', $statements);
        $this->assertMatchesRegularExpression('#<input id="number"[^>]*data-live#', $statements);
        $this->assertMatchesRegularExpression('#<input id="contract"[^>]*data-live#', $statements);
        // Месецът се пише цял (дд.гггг), затова не търси при всеки знак.
        $this->assertDoesNotMatchRegularExpression('#<input id="month"[^>]*data-live#', $statements);

        $this->record(Property::class);
        $other = $this->staff();
        $this->get("/staff/{$other->id}")->assertOk()->assertSee('placeholder="Търсене: № имот, адрес"', false);
    }

    public function test_the_page_has_the_live_search_script(): void
    {
        $this->actingAs($this->staff());
        $html = $this->get('/properties')->getContent();

        // ~0,5 сек. след последния знак; списъкът след формата се подменя; адресът се обновява.
        $this->assertStringContainsString('const LIVE_DELAY = 500;', $html);
        $this->assertStringContainsString("event.target.closest('[data-live]')", $html);
        // Всеки знак отлага търсенето: старият таймер се спира, пуска се нов.
        $this->assertMatchesRegularExpression('#clearTimeout\(liveTimer\);\s*liveTimer = setTimeout\(#', $html);
        $this->assertStringContainsString("fresh = doc.querySelector('form[data-live-search]')", $html);
        $this->assertStringContainsString('history.replaceState(null, \'\', url);', $html);
        $this->assertStringContainsString('if (seq !== liveSeq)', $html);
    }

    public function test_the_list_under_the_form_follows_the_search(): void
    {
        $this->record(Property::class, ['number' => 701, 'city' => 'Тестоград']);
        $this->record(Property::class, ['number' => 702, 'city' => 'Друго село']);
        $this->actingAs($this->staff());

        // Това, което скриптът взима: същата страница с ?q=…, с новия списък след формата.
        $html = $this->get('/properties?show=active&q=Тестоград')->assertOk()->getContent();
        $after = substr($html, strpos($html, 'data-live-search'));
        $this->assertStringContainsString('Тестоград', $after);
        $this->assertStringNotContainsString('Друго село', $after);
    }
}
