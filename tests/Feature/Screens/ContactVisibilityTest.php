<?php

namespace Tests\Feature\Screens;

use App\Enums\OwnerContractType;
use App\Enums\PaymentMethod;
use App\Models\AuditLog;
use App\Models\Beneficiary;
use App\Models\EmailLog;
use App\Models\LeaseContract;
use App\Models\Owner;
use App\Models\Property;
use App\Models\Statement;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserProperty;
use App\Services\LeaseContractService;
use App\Services\OwnerContractService;
use App\Support\Xlsx\XlsxReader;
use Carbon\CarbonImmutable;
use Tests\Support\DossierScenario;

/**
 * Кой вижда телефона и имейла на наемателите и собствениците (PROJECT.md, т. 8,
 * 01.12.2026): администраторът на фирмата, мениджърът (четене и запис, всички
 * имоти) и служител, прикачен към имот на лицето. За всички останали са скрити
 * навсякъде: карта, търсене, справки, Excel, изпращанията на известията.
 * Excel с контакти се изтегля само от тези хора и всяко изтегляне е в журнала.
 * Само измислени данни.
 */
class ContactVisibilityTest extends ScreenTestCase
{
    use DossierScenario;

    private User $manager;

    private Owner $otherOwner;

    private Tenant $otherTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-23 12:00:00'));
        $this->manager = $this->staff();
        $this->buildDossierScenario($this->manager);

        // Втори имот с друг собственик и наемател (никой служител не е прикачен към него).
        $this->actingAs($this->manager);
        $other = Property::factory()->create(['company_id' => $this->company->id, 'number' => 120]);
        $this->otherOwner = Owner::factory()->create(['company_id' => $this->company->id, 'name' => 'Друг Собственик', 'phone' => '0888 400 401', 'email' => 'drug@example.test']);
        $payee = Beneficiary::factory()->create(['company_id' => $this->company->id, 'name' => 'Друг Получател', 'owner_id' => $this->otherOwner->id]);
        app(OwnerContractService::class)->create(['type' => OwnerContractType::RepresentativePercent, 'owner_id' => $this->otherOwner->id,
            'signed_on' => '2026-01-01', 'commission_percent' => '10', 'beneficiary_id' => $payee->id, 'payment_method' => PaymentMethod::Bank,
            'lines' => [['property_id' => $other->id]]]);
        $this->otherTenant = Tenant::factory()->create(['company_id' => $this->company->id, 'name' => 'Друг Наемател', 'phone' => '0888 500 501', 'email' => 'drugnaem@example.test']);
        app(LeaseContractService::class)->create(['tenant_id' => $this->otherTenant->id, 'signed_on' => '2026-06-01', 'lines' => [['property_id' => $other->id, 'rent' => '300']]]);

        // И двата договора за наем изтичат след 20 дни („Изтичащи договори“).
        LeaseContract::query()->update(['end_on' => '2026-12-13']);
        auth()->logout();
    }

    /** Служител с „само прикачените имоти“ и „само четене“, прикачен към апартамент 101. */
    private function attachedStaff(): User
    {
        $user = $this->staff(['property_scope' => 'assigned', 'access_level' => 'read']);
        (new UserProperty)->forceFill(['company_id' => $this->company->id, 'user_id' => $user->id, 'property_id' => $this->flat->id])->save();

        return $user;
    }

    /** @return array<string, User> тези, които виждат контактите на собственика и наемателя на апартамент 101 */
    private function allowed(): array
    {
        return [
            'администратор (само четене)' => $this->staff(['is_company_admin' => true, 'access_level' => 'read']),
            'мениджър' => $this->manager,
            'прикачен служител' => $this->attachedStaff(),
        ];
    }

    /** @return array<string, User> служители, които не виждат контактите */
    private function notAllowed(): array
    {
        return [
            'само четене, всички имоти' => $this->readOnlyStaff(),
            'четене и запис, само прикачените (без имот)' => $this->staff(['property_scope' => 'assigned']),
        ];
    }

    private function xlsx(string $url): array
    {
        return (new XlsxReader)->rows($this->downloaded(fn () => $this->get($url)->assertOk()));
    }

    // ---------------------------------------------------------------- картата

    public function test_allowed_people_see_phone_and_email_on_the_card(): void
    {
        foreach ($this->allowed() as $who => $user) {
            $this->actingAs($user);
            $this->get("/tenants/{$this->boris->id}")->assertOk()->assertSee('0888 300 301')->assertSee('boris@example.test');
            $this->get("/owners/{$this->owner->id}")->assertOk()->assertSee('0888 100 101')->assertSee('petya@example.test');
        }
    }

    public function test_others_see_the_card_without_phone_and_email(): void
    {
        $this->actingAs($this->readOnlyStaff());

        $this->get("/tenants/{$this->boris->id}")->assertOk()->assertSee('Борис Измислен')
            ->assertDontSee('0888 300 301')->assertDontSee('boris@example.test')->assertSee(__('registry.hidden'));
        $this->get("/owners/{$this->owner->id}")->assertOk()->assertSee('Петя Измислена')
            ->assertDontSee('0888 100 101')->assertDontSee('petya@example.test')->assertSee(__('registry.hidden'));
    }

    /** Прикаченият служител вижда само лицата на своите имоти; чуждите не са достъпни изобщо. */
    public function test_attached_staff_does_not_reach_people_of_other_properties(): void
    {
        $this->actingAs($this->attachedStaff());

        $this->get("/tenants/{$this->otherTenant->id}")->assertNotFound();
        $this->get("/owners/{$this->otherOwner->id}")->assertNotFound();
        $this->get('/reports/expiring')->assertOk()->assertSee('Борис Измислен')
            ->assertDontSee('Друг Наемател')->assertDontSee('0888 500 501')->assertDontSee('drug@example.test');
    }

    /**
     * Прикаченият служител вижда контактите само при текущ или предстоящ договор
     * за своя имот (01.12.2026). Бившите вижда само администраторът и мениджърът.
     */
    public function test_attached_staff_sees_contacts_only_for_current_or_upcoming_contracts(): void
    {
        // Имот 130: бивш собственик (прекратен договор), после „собствен“, и предстоящ наемател от 01.01.2027.
        $this->actingAs($this->manager);
        $house = Property::factory()->create(['company_id' => $this->company->id, 'number' => 130]);
        $former = Owner::factory()->create(['company_id' => $this->company->id, 'name' => 'Бивш Собственик', 'phone' => '0888 600 601', 'email' => 'bivsh@example.test']);
        $payee = Beneficiary::factory()->create(['company_id' => $this->company->id, 'name' => 'Бивш Получател', 'owner_id' => $former->id]);
        $owners = app(OwnerContractService::class);
        $old = $owners->create(['type' => OwnerContractType::RepresentativePercent, 'owner_id' => $former->id, 'signed_on' => '2026-01-01',
            'commission_percent' => '10', 'beneficiary_id' => $payee->id, 'payment_method' => PaymentMethod::Bank, 'lines' => [['property_id' => $house->id]]]);
        $old->update(['terminated_on' => '2026-06-01']);
        $owners->create(['type' => OwnerContractType::Own, 'signed_on' => '2026-06-01', 'lines' => [['property_id' => $house->id]]]);
        $future = Tenant::factory()->create(['company_id' => $this->company->id, 'name' => 'Бъдещ Наемател', 'phone' => '0888 700 701', 'email' => 'badesht@example.test']);
        app(LeaseContractService::class)->create(['tenant_id' => $future->id, 'signed_on' => '2027-01-01', 'lines' => [['property_id' => $house->id, 'rent' => '350']]]);
        auth()->logout();

        $attached = $this->attachedStaff();
        (new UserProperty)->forceFill(['company_id' => $this->company->id, 'user_id' => $attached->id, 'property_id' => $house->id])->save();
        $this->actingAs($attached);

        // Текущ (Борис) и предстоящ (Бъдещ Наемател): с контакти.
        $this->get("/tenants/{$this->boris->id}")->assertOk()->assertSee('boris@example.test');
        $this->get("/tenants/{$future->id}")->assertOk()->assertSee('0888 700 701')->assertSee('badesht@example.test');
        // Бивши (Анна — прекратен наем на 101; Бивш Собственик на 130): картата се вижда, контактите — не.
        $this->get("/tenants/{$this->anna->id}")->assertOk()->assertSee('Анна Измислена')
            ->assertDontSee('0888 200 201')->assertDontSee('anna@example.test')->assertSee(__('registry.hidden'));
        $this->get("/owners/{$former->id}")->assertOk()->assertSee('Бивш Собственик')
            ->assertDontSee('0888 600 601')->assertDontSee('bivsh@example.test')->assertSee(__('registry.hidden'));

        // Администраторът и мениджърът виждат и бившите.
        foreach ([$this->staff(['is_company_admin' => true, 'access_level' => 'read']), $this->manager] as $user) {
            $this->actingAs($user);
            $this->get("/tenants/{$this->anna->id}")->assertOk()->assertSee('anna@example.test');
            $this->get("/owners/{$former->id}")->assertOk()->assertSee('bivsh@example.test');
        }
    }

    // ---------------------------------------------------------------- търсене

    public function test_search_by_phone_or_email_only_for_allowed_people(): void
    {
        $this->actingAs($this->manager);
        $this->get('/tenants?q=boris@example.test')->assertOk()->assertSee('Борис Измислен');
        $this->get('/owners?q=0888 100 101')->assertOk()->assertSee('Петя Измислена');

        $this->actingAs($this->readOnlyStaff());
        $this->get('/tenants?q=boris@example.test')->assertOk()->assertDontSee('Борис Измислен');
        $this->get('/owners?q=0888 100 101')->assertOk()->assertDontSee('Петя Измислена');
        $this->get('/tenants?q=Борис')->assertOk()->assertSee('Борис Измислен'); // по име се търси
    }

    // ---------------------------------------------------------------- справката и Excel

    public function test_expiring_report_shows_contacts_only_to_allowed_people(): void
    {
        $this->actingAs($this->manager);
        $this->get('/reports/expiring')->assertOk()->assertSee('0888 300 301')->assertSee('boris@example.test')
            ->assertSee('0888 100 101')->assertSee('petya@example.test')->assertSee('export=xlsx', false);

        foreach ($this->notAllowed() as $who => $user) {
            $this->actingAs($user);
            $page = $this->get('/reports/expiring')->assertOk();
            foreach (['0888 300 301', 'boris@example.test', '0888 100 101', 'petya@example.test', '0888 500 501', 'drugnaem@example.test'] as $contact) {
                $page->assertDontSee($contact);
            }
            $page->assertDontSee('export=xlsx', false); // без бутон за Excel
        }
        $this->actingAs($this->readOnlyStaff());
        $this->get('/reports/expiring')->assertSee('Борис Измислен'); // самата справка се вижда
    }

    public function test_excel_with_contacts_is_refused_to_others_and_not_logged(): void
    {
        foreach ($this->notAllowed() as $who => $user) {
            $this->actingAs($user);
            $this->get('/reports/expiring?export=xlsx')->assertForbidden();
        }
        $this->assertSame(0, AuditLog::query()->withoutGlobalScopes()->where('event', 'downloaded')->count());
    }

    /** Всяко изтегляне на Excel с контакти е в журнала: кой, кога, коя справка (01.12.2026). */
    public function test_every_contacts_excel_download_is_in_the_audit_log(): void
    {
        foreach ($this->allowed() as $who => $user) {
            $this->actingAs($user);
            $rows = json_encode($this->xlsx('/reports/expiring?export=xlsx'), JSON_UNESCAPED_UNICODE);
            $this->assertStringContainsString('boris@example.test', $rows, $who);
            $this->assertStringContainsString('0888 100 101', $rows, $who);

            $entry = AuditLog::query()->withoutGlobalScopes()->where('event', 'downloaded')->latest('id')->firstOrFail();
            $this->assertSame([$this->company->id, $user->id, 'reports', ['report' => 'expiring']],
                [$entry->company_id, $entry->user_id, $entry->auditable_type, $entry->changes], $who);
            $this->assertNotNull($entry->created_at);
        }
        $this->assertSame(3, AuditLog::query()->withoutGlobalScopes()->where('event', 'downloaded')->count());

        // Справка без контакти (свободни имоти) не се записва.
        $this->actingAs($this->manager);
        $this->xlsx('/reports/vacant?export=xlsx');
        $this->assertSame(3, AuditLog::query()->withoutGlobalScopes()->where('event', 'downloaded')->count());
    }

    // ---------------------------------------------------------------- известията

    public function test_statement_sends_show_the_address_only_to_allowed_people(): void
    {
        $statement = Statement::query()->withoutGlobalScopes()->where('tenant_id', $this->boris->id)->firstOrFail();
        (new EmailLog)->forceFill(['company_id' => $this->company->id, 'kind' => 'statement', 'statement_id' => $statement->id, 'tenant_id' => $this->boris->id,
            'intended_to' => 'boris@example.test', 'delivered_to' => 'boris@example.test', 'mode' => 'real', 'status' => EmailLog::SENT, 'sent_at' => now()])->save();

        $this->actingAs($this->manager);
        $this->get("/statements/{$statement->id}")->assertOk()->assertSee('bo***@example.test'); // в записа е само скрит вид (01.12.2026)

        $this->actingAs($this->readOnlyStaff());
        $this->get("/statements/{$statement->id}")->assertOk()->assertSee(__('statements.send.history'))
            ->assertDontSee('bo***@example.test')->assertSee(__('registry.hidden'));
    }
}
