<?php

namespace Tests\Feature\Performance;

use App\Models\Company;
use App\Models\LeaseContract;
use App\Models\PaidUtilityBill;
use App\Models\User;
use App\Models\UtilityDecision;
use App\Services\Demo\DemoVolumeBuilder;
use App\Services\Utilities\UnallocatedUtilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Бързина (решено 12.12.2026): „За решение“ (всички табове), бутонът
 * „решение“, „Взети решения“ и Началото правят еднакъв брой заявки към базата,
 * колкото и редове да има. Две измислени демо фирми, малка и голяма: броят на
 * заявките трябва да е един и същ, а редовете в голямата — повече.
 */
class DecideQueriesTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Измислена-парола-2026';

    /** @var array{small: User, large: User} */
    private array $staff;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['app.allow_demo_data' => true]);

        foreach (['small' => [30, 3], 'large' => [50, 9]] as $size => [$properties, $decisions]) {
            $email = "demo-{$size}@example.test";
            $this->artisan('pms:demo-data', ['--large' => $properties])
                ->expectsQuestion('Имейл на служителя', $email)
                ->expectsQuestion('Име на служителя', 'Демо Служител')
                ->expectsQuestion('Парола (поне 12 знака, не се вижда)', self::PASSWORD)
                ->expectsQuestion('Повторете паролата', self::PASSWORD)
                ->assertSuccessful();
            $this->staff[$size] = User::query()->where('email', $email)->sole();
            $this->decisions($this->staff[$size], $decisions);
        }
    }

    /** Решения „към следващия наемател“ в „Взети решения“ (за проверката „може ли да се отмени“). */
    private function decisions(User $staff, int $count): void
    {
        $bills = PaidUtilityBill::query()->withoutGlobalScopes()->where('company_id', $staff->company_id)->orderBy('id')->limit($count)->get();
        $lease = LeaseContract::query()->withoutGlobalScopes()->where('company_id', $staff->company_id)->orderByDesc('id')->firstOrFail();
        foreach ($bills as $bill) {
            $property = DB::table('paid_utility_bill_parts')->where('paid_utility_bill_id', $bill->id)->value('property_id');
            (new UtilityDecision)->forceFill([
                'company_id' => $staff->company_id, 'paid_utility_bill_id' => $bill->id, 'property_id' => $property,
                'kind' => UtilityDecision::NEXT_TENANT, 'lease_contract_id' => $lease->id, 'amount' => '1.00',
                'reason' => 'Измислено', 'decided_by' => $staff->id, 'decided_at' => now(),
            ])->save();
        }
    }

    /** Броят на заявките за една заявка към страницата. */
    private function queries(User $staff, string $method, string $url, array $data = []): int
    {
        $staff->forceFill(['two_factor_secret' => encrypt('x'), 'two_factor_confirmed_at' => now()]);
        $this->actingAs($staff);
        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });
        $response = $method === 'GET' ? $this->get($url) : $this->post($url, $data);
        $this->assertContains($response->status(), [200, 302], $url);
        DB::getEventDispatcher()->forget(\Illuminate\Database\Events\QueryExecuted::class);
        Auth::forgetUser();

        return $count;
    }

    private function items(User $staff): array
    {
        $this->actingAs($staff);
        $items = app(UnallocatedUtilities::class)->items();
        Auth::forgetUser();

        return $items;
    }

    public function test_the_large_company_has_more_rows(): void
    {
        $small = $this->items($this->staff['small']);
        $large = $this->items($this->staff['large']);

        $this->assertGreaterThan(count($small['decide']), count($large['decide']));
        $this->assertGreaterThan(count($small['waiting']), count($large['waiting']));
    }

    public function test_every_tab_of_the_decide_page_does_not_grow_with_rows(): void
    {
        foreach (['import', 'awaiting', 'decide', 'waiting'] as $tab) {
            $this->assertSame(
                $this->queries($this->staff['small'], 'GET', "/utility-decide?tab={$tab}"),
                $this->queries($this->staff['large'], 'GET', "/utility-decide?tab={$tab}"),
                "Табът {$tab}",
            );
        }
    }

    public function test_the_decision_button_does_not_grow_with_rows(): void
    {
        $post = function (User $staff) {
            $item = $this->items($staff)['decide'][0];

            return $this->queries($staff, 'POST', '/utility-unallocated/manager',
                ['bill' => $item->bill->id, 'property' => $item->propertyId, 'reason' => 'Измислено']);
        };

        $this->assertSame($post($this->staff['small']), $post($this->staff['large']));
    }

    public function test_the_home_page_does_not_grow_with_rows(): void
    {
        $this->assertSame(
            $this->queries($this->staff['small'], 'GET', '/dashboard'),
            $this->queries($this->staff['large'], 'GET', '/dashboard'),
        );
    }

    public function test_both_companies_are_demo_companies_only(): void
    {
        $this->assertSame(2, Company::query()->where('name', 'like', 'Демо Имоти%')->count());
        $this->assertNotSame($this->staff['small']->company_id, $this->staff['large']->company_id);
    }

    /** Проверка, че мерилката е вярна: страница, която безспорно не зависи от редовете. */
    public function test_the_counter_counts(): void
    {
        $this->assertGreaterThan(0, $this->queries($this->staff['small'], 'GET', '/utility-decide?tab=import'));
        $this->assertSame(DemoVolumeBuilder::HARD_CASES, 15);
    }
}
