<?php

namespace Tests\Feature\Commands;

use App\Models\Company;
use App\Models\LedgerEntry;
use App\Models\PaidUtilityBill;
use App\Models\PeriodLock;
use App\Models\Property;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Models\UtilityImportIssue;
use App\Services\Demo\DemoVolumeBuilder;
use App\Services\Utilities\UnallocatedUtilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * pms:demo-data --large=N: новата демо фирма се пълни с измислени данни в
 * реалния размер (за мерене на бързината): N имота, по два абоната на имот,
 * платени сметки за 4 месеца (3 издадени, последният генериран). Само при
 * ALLOW_DEMO_DATA=true и само в демо фирма. Тук размерът е малък, за бързина.
 */
class DemoVolumeTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Измислена-парола-2026';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['app.allow_demo_data' => true]);
    }

    private function runLarge(int $properties)
    {
        return $this->artisan('pms:demo-data', ['--large' => $properties])
            ->expectsQuestion('Имейл на служителя', 'demo-large@example.test')
            ->expectsQuestion('Име на служителя', 'Демо Служител')
            ->expectsQuestion('Парола (поне 12 знака, не се вижда)', self::PASSWORD)
            ->expectsQuestion('Повторете паролата', self::PASSWORD);
    }

    private function rows(string $model, Company $company): int
    {
        return $model::query()->withoutGlobalScopes()->where('company_id', $company->id)->count();
    }

    public function test_large_fills_the_new_demo_company_in_real_size(): void
    {
        $other = Company::factory()->create(['name' => 'Друга Измислена ООД']);

        $this->runLarge(24)->assertSuccessful();

        $company = Company::query()->where('name', 'like', 'Демо Имоти%')->latest('id')->firstOrFail();
        $this->assertSame(24, $this->rows(Property::class, $company));
        $this->assertGreaterThanOrEqual(2 * (24 - 15), $this->rows(UtilityAccount::class, $company) - 11);
        // Четири месеца сметки: поне по една на абонат с номер на месец (някои месеци се пропускат).
        $this->assertGreaterThan(3 * (24 - 15) * 2, $this->rows(PaidUtilityBill::class, $company));
        $this->assertSame(3, $this->rows(PeriodLock::class, $company));
        $this->assertGreaterThan(0, $this->rows(LedgerEntry::class, $company));
        $this->assertGreaterThan(0, UtilityImportIssue::query()->withoutGlobalScopes()->where('company_id', $company->id)
            ->where('status', UtilityImportIssue::OPEN)->count());

        // „Искат решение“ и „Чакат месеца“ не са празни (празни имоти, генериран последен месец).
        $this->actingAs(User::query()->where('email', 'demo-large@example.test')->sole());
        $items = app(UnallocatedUtilities::class)->items();
        $this->assertNotEmpty($items['decide']);
        $this->assertNotEmpty($items['waiting']);
        Auth::forgetUser();

        // Нищо в другата фирма; командата не оставя влязъл потребител.
        foreach ([Property::class, UtilityAccount::class, PaidUtilityBill::class, PeriodLock::class, LedgerEntry::class] as $model) {
            $this->assertSame(0, $this->rows($model, $other), $model);
        }
    }

    public function test_the_command_logs_nobody_in(): void
    {
        $this->runLarge(16)->assertSuccessful();

        $this->assertFalse(Auth::hasUser());
    }

    public function test_large_refuses_without_permission_in_env(): void
    {
        config(['app.allow_demo_data' => false]);

        $this->artisan('pms:demo-data', ['--large' => 20])->assertFailed();
        $this->assertSame(0, Company::query()->where('name', 'like', 'Демо Имоти%')->count());
    }

    public function test_builder_refuses_a_company_that_is_not_a_demo_company(): void
    {
        $company = Company::factory()->create(['name' => 'Истинска ООД']);

        $this->expectException(\LogicException::class);
        app(DemoVolumeBuilder::class)->add($company, 20);
    }

    public function test_builder_refuses_without_permission_in_env(): void
    {
        config(['app.allow_demo_data' => false]);
        $company = Company::factory()->create(['name' => 'Демо Имоти 1 ООД']);

        $this->expectException(\LogicException::class);
        app(DemoVolumeBuilder::class)->add($company, 20);
    }

    public function test_size_must_be_at_least_the_hard_cases(): void
    {
        $this->artisan('pms:demo-data', ['--large' => 10])->assertFailed();
        $this->assertSame(0, Company::query()->where('name', 'like', 'Демо Имоти%')->count());
    }
}
