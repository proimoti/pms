<?php

namespace Tests\Feature\Payments;

use App\Models\Fund;
use App\Models\FundProperty;
use App\Models\Property;
use App\Models\User;
use App\Services\Payments\ManualOperationService;
use Carbon\CarbonImmutable;
use Tests\Feature\Screens\ScreenTestCase;

/**
 * Ръчна операция (PROJECT.md, т. 8, 05.12.2026), стъпка 5: приключване на фонд.
 * Остатъкът се прехвърля с ръчна операция, после фондът се архивира; архивът
 * предупреждава при остатък (не спира).
 *
 * - картата на фонд с остатък показва предупреждение с остатъка, а
 *   потвърждението за архивиране го казва;
 * - архивиране с остатък минава, но с предупреждение; архивираният фонд с
 *   остатък го показва в картата;
 * - след прехвърлянето (остатък 0) — без предупреждение.
 *
 * Пример: фонд „Вход“ с № 951; в касата са събрани 40 € за фонда. „Днес“ е
 * 10.01.2027. Само измислени данни.
 */
class ManualOperationFundArchiveTest extends ScreenTestCase
{
    private User $admin;

    private Fund $fund;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-01-10 12:00:00'));
        $this->admin = $this->staff(['is_company_admin' => true]);
        $property = $this->record(Property::class, ['number' => 951]);
        $this->actingAs($this->admin);

        $this->fund = Fund::query()->create(['name' => 'Вход Измислен']);
        FundProperty::query()->create(['fund_id' => $this->fund->id, 'property_id' => $property->id]);
        // Събрани 40 € в касата за фонда: остатък 40.
        $this->operation(['account' => 'cash'], ['account' => 'fund', 'fund_id' => $this->fund->id], '40', 'Събрани в брой (измислено)');
    }

    private function operation(array $debit, array $credit, string $amount, string $reason): void
    {
        app(ManualOperationService::class)->record(['operated_on' => '08.01.2027', 'amount' => $amount, 'reason' => $reason,
            'debit' => $debit, 'credit' => $credit]);
    }

    public function test_card_warns_about_the_remainder_before_archiving(): void
    {
        $page = $this->get("/funds/{$this->fund->id}")->assertOk();
        $page->assertSee('Във фонда има остатък 40,00 €');
        // Потвърждението за архивиране казва остатъка.
        $page->assertSee('остатък 40,00 €. Да се архивира ли все пак?');
    }

    public function test_archiving_with_a_remainder_works_but_warns(): void
    {
        $this->post("/funds/{$this->fund->id}/archive")->assertRedirect("/funds/{$this->fund->id}")
            ->assertSessionHas('warning', 'Фондът е архивиран с остатък 40,00 €. Прехвърлете го с ръчна операция.');
        $this->assertNotNull($this->fund->fresh()->archived_at);

        $this->get("/funds/{$this->fund->id}")->assertOk()->assertSee('Архивиран фонд с остатък 40,00 €');
    }

    public function test_after_the_transfer_there_is_no_warning(): void
    {
        $this->operation(['account' => 'fund', 'fund_id' => $this->fund->id], ['account' => 'income'], '40', 'Приключване на фонда (измислено)');

        $page = $this->get("/funds/{$this->fund->id}")->assertOk();
        $page->assertDontSee('Във фонда има остатък')->assertDontSee('Да се архивира ли все пак?');
        $page->assertSee(__('registry.archive_confirm'));

        $this->post("/funds/{$this->fund->id}/archive")->assertRedirect("/funds/{$this->fund->id}")
            ->assertSessionHas('status', __('registry.archived'))->assertSessionMissing('warning');
        $this->get("/funds/{$this->fund->id}")->assertOk()->assertDontSee('с остатък');
    }

    public function test_a_negative_remainder_also_warns(): void
    {
        // Платено от фонда повече от събраното: остатък −10.
        $this->operation(['account' => 'fund', 'fund_id' => $this->fund->id], ['account' => 'bank'], '50', 'Ремонт (измислено)');

        $this->get("/funds/{$this->fund->id}")->assertOk()->assertSee('Във фонда има остатък -10,00 €');
        $this->post("/funds/{$this->fund->id}/archive")->assertSessionHas('warning', 'Фондът е архивиран с остатък -10,00 €. Прехвърлете го с ръчна операция.');
    }
}
