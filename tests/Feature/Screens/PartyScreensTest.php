<?php

namespace Tests\Feature\Screens;

use App\Enums\PartyKind;
use App\Models\Owner;
use App\Models\Tenant;

/** Екраните „Собственици“ и „Наематели“ (еднакви полета). */
class PartyScreensTest extends ScreenTestCase
{
    private const SECTIONS = ['owners' => Owner::class, 'tenants' => Tenant::class];

    public function test_staff_creates_an_individual_with_an_automatic_number(): void
    {
        $this->actingAs($this->staff());

        foreach (self::SECTIONS as $section => $class) {
            $response = $this->post("/{$section}", ['name' => 'Иван Измислен', 'phone' => '0888000000']);

            $party = $class::query()->sole();
            $response->assertRedirect("/{$section}/{$party->id}");
            $this->assertSame(1, $party->number);
            $this->get("/{$section}/{$party->id}")->assertSee('Иван Измислен');
        }
        $this->assertSame(PartyKind::Individual, Tenant::query()->sole()->kind);
        $this->get('/tenants/'.Tenant::query()->sole()->id)->assertSee('Физическо лице');
    }

    /** Наемател: с ЕИК е юридическо лице; видът не се избира (PROJECT.md, т. 8, 01.12.2026). */
    public function test_eik_makes_a_legal_tenant(): void
    {
        $this->actingAs($this->staff());

        $this->post('/tenants', ['name' => 'Тест Гама ООД', 'eik' => '000000000'])->assertSessionHasNoErrors();
        $tenant = Tenant::query()->sole();
        $this->assertSame([PartyKind::Legal, '000000000'], [$tenant->kind, $tenant->eik]);
        $this->get("/tenants/{$tenant->id}")->assertSee('Юридическо лице')->assertSee('000000000');

        // Изпратеният вид не се взима предвид: без ЕИК е физическо лице.
        $this->post('/tenants', ['kind' => 'legal', 'name' => 'Тест Делта ООД'])->assertSessionHasNoErrors();
        $this->assertSame(PartyKind::Individual, Tenant::query()->where('name', 'Тест Делта ООД')->sole()->kind);

        // Махнат ЕИК: става физическо лице.
        $this->put("/tenants/{$tenant->id}", ['number' => $tenant->number, 'name' => 'Тест Гама ООД', 'eik' => ''])->assertSessionHasNoErrors();
        $this->assertSame([PartyKind::Individual, null], [$tenant->fresh()->kind, $tenant->fresh()->eik]);
    }

    /** Собственик: без ЕИК и вид (01.12.2026) — няма ги във формата и картата, изпратени не се пазят. */
    public function test_owner_has_no_eik_and_no_kind(): void
    {
        $this->actingAs($this->staff());

        $this->get('/owners/create')->assertOk()->assertDontSee('name="eik"', false)->assertDontSee(__('registry.fields.eik'));
        $this->post('/owners', ['name' => 'Тест Гама ООД', 'eik' => '000000000', 'kind' => 'legal'])->assertSessionHasNoErrors();
        $owner = Owner::query()->sole();
        $this->assertArrayNotHasKey('eik', $owner->getAttributes());
        $this->get("/owners/{$owner->id}")->assertOk()->assertDontSee('000000000')
            ->assertDontSee(__('registry.fields.kind'))->assertDontSee(__('registry.fields.eik'))
            ->assertDontSee('Юридическо лице')->assertDontSee('Физическо лице');
        $this->get("/owners/{$owner->id}/edit")->assertOk()->assertDontSee('name="eik"', false);
    }

    /** Без адрес и МОЛ (01.12.2026): формата и картата нямат такива полета, изпратените не се пазят. */
    public function test_no_address_and_no_manager(): void
    {
        $this->actingAs($this->staff());

        foreach (self::SECTIONS as $section => $class) {
            $form = $this->get("/{$section}/create")->assertOk();
            foreach (['kind', 'manager_name', 'country', 'postal_code', 'city', 'street', 'street_number', 'apartment'] as $field) {
                $form->assertDontSee('name="'.$field.'"', false);
            }
            $form->assertDontSee(__('registry.fields.manager_name'))->assertDontSee(__('registry.fields.address'));

            $this->post("/{$section}", ['name' => 'Тест Фирма ООД', 'manager_name' => 'Някой', 'city' => 'София', 'street' => 'ул. Измислена'])
                ->assertSessionHasNoErrors();
            $party = $class::query()->sole();
            $this->assertArrayNotHasKey('street', $party->getAttributes());
            $this->get("/{$section}/{$party->id}")->assertDontSee('Някой')->assertDontSee('ул. Измислена')
                ->assertDontSee(__('registry.fields.manager_name'))->assertDontSee(__('registry.fields.address'));
        }
    }

    public function test_eik_must_be_9_or_13_digits(): void
    {
        $this->actingAs($this->staff());

        $this->post('/tenants', ['name' => 'Тест ООД', 'eik' => '123'])->assertSessionHasErrors('eik');
    }

    public function test_same_name_shows_a_warning_before_creating_a_second_record(): void
    {
        $this->record(Owner::class, ['name' => 'Иван Измислен', 'number' => 4]);
        $this->actingAs($this->staff());

        $this->from('/owners/create')
            ->post('/owners', ['name' => '  иван   ИЗМИСЛЕН '])
            ->assertRedirect('/owners/create')
            ->assertSessionHas('similar_names');
        $this->assertSame(1, Owner::query()->count());

        $this->get('/owners/create')->assertSee('Вече има запис с подобно име')->assertSee('№ 4');

        $this->post('/owners', ['name' => 'Иван Измислен', 'confirm_similar_name' => '1'])
            ->assertSessionHasNoErrors();
        $this->assertSame(2, Owner::query()->count());
    }

    /**
     * Подобно име (01.12.2026): главни и малки букви, препинателни знаци и
     * разменени имена също дават предупреждение; съвсем друго име — не.
     */
    public function test_similar_names_warn_too(): void
    {
        $this->record(Tenant::class, ['name' => 'Иван Петров Измислен', 'number' => 7]);
        $this->record(Tenant::class, ['name' => 'Тест Гама ООД', 'number' => 8]);
        $this->actingAs($this->staff());

        foreach (['Измислен Иван Петров', 'ИВАН петров измислен', 'Тест Гама ООД.', 'Тест „Гама“ ООД', 'тест гама, ООД'] as $name) {
            $this->from('/tenants/create')->post('/tenants', ['name' => $name])
                ->assertRedirect('/tenants/create')->assertSessionHas('similar_names');
        }
        $this->assertSame(2, Tenant::query()->count());

        $this->post('/tenants', ['name' => 'Иван Петров'])->assertSessionMissing('similar_names');
        $this->post('/tenants', ['name' => 'Тест Делта ООД'])->assertSessionMissing('similar_names');
        $this->assertSame(4, Tenant::query()->count());
    }

    /** Подобно име и в малкия прозорец „+ Нов“ от договора. */
    public function test_similar_name_warns_in_the_small_window(): void
    {
        $this->record(Owner::class, ['name' => 'Иван Петров Измислен', 'number' => 3]);
        $this->actingAs($this->staff());

        $this->from('/owners/create?popup=1')->post('/owners', ['popup' => '1', 'name' => 'Измислен Иван Петров'])
            ->assertRedirect('/owners/create?popup=1')->assertSessionHas('similar_names');
        $this->get('/owners/create?popup=1')->assertSee(__('registry.similar_warning'))->assertSee('№ 3');
        $this->assertSame(1, Owner::query()->count());
    }

    /** Където се избира наемател или собственик: номер + име (01.12.2026). */
    public function test_pickers_show_number_and_name(): void
    {
        $this->record(Tenant::class, ['name' => 'Иван Измислен', 'number' => 41]);
        $this->record(Owner::class, ['name' => 'Иван Измислен', 'number' => 42]);
        $this->actingAs($this->staff());

        $this->get('/lease-contracts/create')->assertOk()->assertSee('№ 41 Иван Измислен');
        $this->get('/owner-contracts/create')->assertOk()->assertSee('№ 42 Иван Измислен');
    }

    public function test_search_by_name_number_or_eik(): void
    {
        // Постоянни телефон и имейл: случайните понякога съдържат „31“ и търсенето ги намира.
        $fixed = ['phone' => '0888000000'];
        $this->record(Tenant::class, ['name' => 'Мария Измислена', 'number' => 31, 'email' => 'maria@example.test'] + $fixed);
        $this->record(Tenant::class, ['name' => 'Тест Делта ООД', 'eik' => '111111111', 'email' => 'delta@example.test'] + $fixed);
        $this->actingAs($this->staff());

        $this->get('/tenants?q=Мария')->assertSee('Мария Измислена')->assertDontSee('Тест Делта ООД');
        $this->get('/tenants?q=31')->assertSee('Мария Измислена')->assertDontSee('Тест Делта ООД');
        $this->get('/tenants?q=111111111')->assertSee('Тест Делта ООД')->assertDontSee('Мария Измислена');
    }

    public function test_list_shows_only_own_company(): void
    {
        $this->record(Owner::class, ['name' => 'Наш Собственик']);
        $this->record(Owner::class, ['name' => 'Чужд Собственик'], $this->otherCompany);
        $this->actingAs($this->staff());

        $this->get('/owners')->assertSee('Наш Собственик')->assertDontSee('Чужд Собственик');
    }

    public function test_staff_edits_archives_and_restores(): void
    {
        $tenant = $this->record(Tenant::class, ['name' => 'Старо Име']);
        $this->actingAs($this->staff());

        $this->put("/tenants/{$tenant->id}", ['number' => $tenant->number, 'name' => 'Ново Име'])
            ->assertRedirect("/tenants/{$tenant->id}");
        $this->assertSame('Ново Име', $tenant->fresh()->name);

        $this->post("/tenants/{$tenant->id}/archive");
        $this->assertNotNull($tenant->fresh()->archived_at);
        $this->post("/tenants/{$tenant->id}/restore");
        $this->assertNull($tenant->fresh()->archived_at);
    }

    public function test_user_with_assigned_properties_sees_no_owners_or_tenants_yet(): void
    {
        $owner = $this->record(Owner::class, ['name' => 'Скрит Собственик']);
        $this->actingAs($this->assignedOnlyStaff());

        $this->get('/owners')->assertOk()->assertDontSee('Скрит Собственик');
        $this->get("/owners/{$owner->id}")->assertNotFound();
    }
}
