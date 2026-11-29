<?php

namespace Tests\Feature\Charges;

use App\Enums\OwnerContractType;
use App\Enums\PaymentMethod;
use App\Models\ExportBatch;
use App\Models\PaidUtilityBill;
use App\Models\Property;
use App\Models\Provider;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Charges\Issuer;
use App\Services\Charges\MonthWorksheet;
use App\Services\Export\ExportBatches;
use App\Services\Export\ExportComparison;
use App\Services\Export\ExportSettings;
use App\Services\LeaseContractService;
use App\Services\OwnerContractService;
use App\Services\Utilities\UtilityAccountService;
use App\Services\Utilities\UtilityDecisions;
use App\Services\Utilities\UtilityImporter;
use App\Support\Xlsx\XlsxReader;
use App\Support\Xlsx\XlsxWriter;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Screens\ScreenTestCase;
use Tests\Support\DossierScenario;

/**
 * Сравняване на експортния файл от Access с пакета на програмата (PROJECT.md,
 * „План до истинската работа“, 28–29.11.2026). Качва се файлът за Микроинвест,
 * направен от Access (същият шаблон, колони A–O), избира се пакет и се
 * показват разликите. Нищо не се записва; каченият файл се трие веднага.
 *
 * Съпоставяне на кръгове (G — номерът на документа — не се сравнява):
 * 1) еднакви A, B, C и J; 2) различно J; 3) различна дата (C, или I/O ≠ C);
 * 4) различна сума; 5) различна сметка (едната страна, сумата, датата и
 * основанието са еднакви); остатъкът — само в единия файл. Отрицателна сума с
 * разменени сметки е същият ред („записано обратно“). D–F, H, K–N — само по
 * едно общо предупреждение за файла. Сборове по сметка (и по аналитика).
 *
 * „Файлът от Access“ в тестовете е файлът на програмата за пакета, с умишлени
 * разлики. Пакетът е като в ExportFileTest (януари 2027). Само измислени данни.
 */
class ExportCompareTest extends ScreenTestCase
{
    use DossierScenario;

    private User $user;

    private ExportBatch $january;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-01-10 12:00:00'));
        $this->user = $this->staff(['is_company_admin' => true]);
        $this->buildDossierScenario($this->user);

        $fixed = Property::factory()->create(['company_id' => $this->company->id, 'number' => 103]);
        app(OwnerContractService::class)->create(['type' => OwnerContractType::RepresentativeFixed, 'owner_id' => $this->owner->id,
            'signed_on' => '2026-01-01', 'payment_method' => PaymentMethod::Cash, 'lines' => [['property_id' => $fixed->id, 'fixed_amount' => '460']]]);
        auth()->logout();
        $hristo = Tenant::factory()->create(['company_id' => $this->company->id, 'name' => 'Христо Измислен']);
        $this->actingAs($this->user);
        app(LeaseContractService::class)->create(['tenant_id' => $hristo->id, 'signed_on' => '2026-12-01',
            'lines' => [['property_id' => $this->empty->id, 'rent' => '400']]]);

        $provider = Provider::query()->sole();
        $accounts = app(UtilityAccountService::class);
        $accounts->create(['provider_id' => $provider->id, 'number' => '0099999', 'kind' => 'electricity', 'billing' => 'actual', 'valid_from' => '2026-12-01',
            'properties' => [['property_id' => $this->flat->id, 'share' => '50'], ['property_id' => $this->empty->id, 'share' => '50']]]);
        $accounts->create(['provider_id' => $provider->id, 'number' => '0055555', 'kind' => 'electricity', 'billing' => 'actual', 'valid_from' => '2026-12-01',
            'properties' => [['property_id' => $fixed->id]]]);
        app(UtilityImporter::class)->import($this->easypayFile([
            ['ref' => 990101, 'date' => '2027-01-05 10:00:00', 'number' => 99999, 'provider' => 'IZM EL', 'amount' => 60.00],
            ['ref' => 990102, 'date' => '2027-01-06 10:00:00', 'number' => 55555, 'provider' => 'IZM EL', 'amount' => 33.00],
        ]), 'jan.xlsx');
        app(UtilityDecisions::class)->toManager(PaidUtilityBill::query()->where('reference', '990102')->sole(), $fixed->id, 'Свободен имот (измислено)');

        app(MonthWorksheet::class)->generate('2027-01');
        app(Issuer::class)->issueMonth('2027-01');

        app(ExportSettings::class)->save([
            'tenant' => '418', 'deposit' => '491', 'owner' => '408', 'utility' => '407', 'fund' => '406',
            'revenue_representative_percent' => '703/1', 'revenue_representative_fixed' => '703/2', 'revenue_sublease_individual' => '703/3',
            'revenue_sublease_legal' => '703/4', 'revenue_own' => '417/1', 'revenue_penalty' => '703/9', 'revenue_other' => '709',
            'manager_cost' => '609/2', 'include_paid_bills' => '1', 'bank_epay' => '503/2', 'bank_easypay' => '503/3', 'kind_electricity' => '1', 'kind_common' => '9',
        ]);
        $this->january = app(ExportBatches::class)->create(CarbonImmutable::parse('2027-01-01'));
    }

    // ------------------------------------------------------------------ помощни

    /** Редовете на файла на програмата за пакета (първият е заглавният), както ги чете XlsxReader. */
    private function programRows(): array
    {
        return (new XlsxReader)->rows($this->downloaded(fn () => $this->get("/export/batches/{$this->january->id}/download")));
    }

    /** Индексът на първия ред (от 1), чиито сметки (B) отговарят на шаблона. */
    private function find(array $rows, string $pattern): int
    {
        foreach ($rows as $i => $row) {
            if ($i > 0 && preg_match($pattern, $row[1] ?? '')) {
                return $i;
            }
        }
        $this->fail("Няма ред {$pattern}");
    }

    /** „Файлът от Access“: редовете, записани наново като xlsx (числата като числа). */
    private function accessFile(array $rows): string
    {
        $sheet = [];
        foreach ($rows as $i => $row) {
            $line = [];
            for ($c = 0; $c < 15; $c++) {
                $value = $row[$c] ?? null;
                $line[] = $i > 0 && is_string($value) && is_numeric($value) && in_array($c, [0, 2, 8, 14], true) ? $value + 0 : ($value === '' ? null : $value);
            }
            $sheet[] = $line;
        }
        $path = $this->tempFile();
        (new XlsxWriter)->write($path, $sheet);

        return $path;
    }

    private function compare(array $rows): array
    {
        return app(ExportComparison::class)->compare((new XlsxReader)->rows($this->accessFile($rows)), $this->january);
    }

    private function total(array $result, string $account): array
    {
        return collect($result['totals'])->firstWhere('account', $account) ?? $this->fail("Няма сбор за {$account}");
    }

    // ------------------------------------------------------------------ съпоставянето

    public function test_the_programs_own_file_has_no_differences(): void
    {
        $rows = $this->programRows();
        $result = $this->compare($rows);

        $this->assertNull($result['error']);
        $this->assertSame(count($rows) - 1, $result['equal']);
        $this->assertSame([[], [], [], [], []], [$result['differences'], $result['only_access'], $result['only_program'], $result['reversed'], $result['warnings']]);
        $this->assertNotEmpty($result['totals']);
        foreach ($result['totals'] as $total) {
            $this->assertSame(0, $total['difference'], $total['account']);
        }
    }

    public function test_different_amount(): void
    {
        $rows = $this->programRows();
        $rent = $this->find($rows, '#^418/.*-408/#');
        $rows[$rent][0] = (string) ((float) $rows[$rent][0] + 10);

        $result = $this->compare($rows);

        $this->assertCount(1, $result['differences']);
        $this->assertSame('amount', $result['differences'][0]['kind']);
        $this->assertSame($rows[$rent][1], $result['differences'][0]['access']['accounts']);
        $this->assertSame($result['differences'][0]['access']['cents'] - 1000, $result['differences'][0]['program']['cents']);
        $this->assertSame(1000, $this->total($result, '418')['difference'], 'сборът по 418 (дебит) е по-голям с 10 €');
        $this->assertSame(-1000, $this->total($result, '408')['difference'], 'а по 408 — кредитът');
        $this->assertSame(count($rows) - 2, $result['equal']);
    }

    public function test_different_accounts(): void
    {
        $rows = $this->programRows();
        $rent = $this->find($rows, '#^418/.*-408/#');
        $program = $rows[$rent][1];
        $rows[$rent][1] = preg_replace('#-408/(\d+)/#', '-408/9$1/', $program);

        $result = $this->compare($rows);

        $this->assertSame(['accounts'], array_column($result['differences'], 'kind'));
        $this->assertSame([$rows[$rent][1], $program], [$result['differences'][0]['access']['accounts'], $result['differences'][0]['program']['accounts']]);
        $this->assertSame([], $result['only_access']);
        $detail = collect($this->total($result, '408')['details'])->firstWhere('account', explode('-', $rows[$rent][1])[1]);
        $this->assertNotNull($detail, 'сборът по аналитика показва новата');
    }

    public function test_different_date_also_when_only_i_or_o_differ(): void
    {
        $rows = $this->programRows();
        $rent = $this->find($rows, '#^418/.*-408/#');
        foreach ([2, 8, 14] as $c) { // C, I и O: 01.12.2026
            $rows[$rent][$c] = (string) ((int) $rows[$rent][$c] - 31);
        }
        $other = $this->find($rows, '#^418/.*-417/#');
        $rows[$other][8] = (string) ((int) $rows[$other][8] - 31); // само I

        $result = $this->compare($rows);

        $this->assertSame(['date', 'date'], array_column($result['differences'], 'kind'));
        $this->assertSame(['01.12.2026', '01.01.2027'], [$result['differences'][0]['access']['date'], $result['differences'][0]['program']['date']]);
        $this->assertStringContainsString('01.12.2026', $result['differences'][1]['access']['date']);
    }

    public function test_different_basis(): void
    {
        $rows = $this->programRows();
        $rent = $this->find($rows, '#^418/.*-408/#');
        $rows[$rent][9] = 'Друго';

        $result = $this->compare($rows);

        $this->assertSame(['basis'], array_column($result['differences'], 'kind'));
        $this->assertSame(['Друго', __('export.file.basis.rent')], [$result['differences'][0]['access']['basis'], $result['differences'][0]['program']['basis']]);
    }

    public function test_rows_only_in_one_file(): void
    {
        $rows = $this->programRows();
        $removed = $rows[$this->find($rows, '#^418/.*-417/#')];
        $rows = array_values(array_filter($rows, fn ($row) => $row !== $removed));
        $extra = $rows[1];
        [$extra[0], $extra[1], $extra[9]] = ['77', '411/1-709', 'Друго'];
        $rows[] = $extra;

        $result = $this->compare($rows);

        $this->assertSame([], $result['differences']);
        $this->assertSame(['411/1-709'], array_column($result['only_access'], 'accounts'));
        $this->assertSame([$removed[1]], array_column($result['only_program'], 'accounts'));
        $this->assertSame(count($rows), $result['only_access'][0]['line'], 'номерът на реда във файла от Access');
        $this->assertSame(7700, $this->total($result, '411')['difference']);
    }

    public function test_negative_amount_with_swapped_accounts_is_the_same_row(): void
    {
        $rows = $this->programRows();
        $rent = $this->find($rows, '#^418/.*-408/#');
        [$debit, $credit] = explode('-', $rows[$rent][1], 2);
        $rows[$rent][0] = (string) -((float) $rows[$rent][0]);
        $rows[$rent][1] = $credit.'-'.$debit;

        $result = $this->compare($rows);

        $this->assertSame(count($rows) - 1, $result['equal']);
        $this->assertSame([], $result['differences']);
        $this->assertCount(1, $result['reversed']);
        $this->assertSame($credit.'-'.$debit, $result['reversed'][0]['access']['accounts']);
        foreach ($result['totals'] as $total) {
            $this->assertSame(0, $total['difference'], $total['account']);
        }
    }

    public function test_account_analytics_with_a_dash_are_read(): void
    {
        $rows = $this->programRows();
        $extra = $rows[1];
        [$extra[0], $extra[1]] = ['12', '418/5/101-407/0012345-1'];
        $rows[] = $extra;
        [$extra[0], $extra[1]] = ['12', '407/0012345-1-503/3']; // тирето и в дебита
        $rows[] = $extra;

        $result = $this->compare($rows);

        $this->assertSame([], $result['invalid']);
        $this->assertSame(['418/5/101-407/0012345-1', '407/0012345-1-503/3'], array_column($result['only_access'], 'accounts'));
        $detail = collect($this->total($result, '407')['details'])->firstWhere('account', '407/0012345-1');
        $this->assertSame([1200, 1200], [$detail['access_debit'], $detail['access_credit']], 'и двата реда са на 407/0012345-1');
    }

    public function test_document_number_is_not_compared(): void
    {
        $rows = $this->programRows();
        foreach (array_keys($rows) as $i) {
            if ($i > 0) {
                $rows[$i][6] = 'ACC-'.$i;
            }
        }

        $this->assertSame(count($rows) - 1, $this->compare($rows)['equal']);
    }

    public function test_amount_and_date_as_text_are_read(): void
    {
        $rows = $this->programRows();
        $rent = $this->find($rows, '#^418/.*-408/#');
        $rows[$rent][0] = number_format((float) $rows[$rent][0], 2, ',', ' ').' €';
        $rows[$rent][2] = $rows[$rent][8] = $rows[$rent][14] = '01.01.2027';

        $result = $this->compare($rows);

        $this->assertSame(count($rows) - 1, $result['equal']);
        $this->assertSame([], $result['invalid']);
    }

    public function test_other_columns_give_one_warning_for_the_whole_file(): void
    {
        $rows = $this->programRows();
        $rows[1][7] = 'ПО';
        $rows[2][7] = 'ПО';
        $rows[1][3] = 'Партньор (измислен)';
        $rows[2][12] = '2';

        $result = $this->compare($rows);

        $this->assertSame(count($rows) - 1, $result['equal'], 'редовете пак са еднакви');
        $this->assertSame([
            __('export.compare.warnings.column', ['column' => 'D', 'expected' => __('export.compare.warnings.empty'), 'count' => 1, 'line' => 2]),
            __('export.compare.warnings.column', ['column' => 'H', 'expected' => '„МО“', 'count' => 2, 'line' => 2]),
            __('export.compare.warnings.column', ['column' => 'M', 'expected' => '„1“', 'count' => 1, 'line' => 3]),
        ], $result['warnings']);
    }

    public function test_bad_rows_are_listed_and_the_rest_compared(): void
    {
        $rows = $this->programRows();
        $rows[1][0] = 'много';
        $rows[2][2] = '32.13.2027';
        $rows[3][1] = '418';

        $result = $this->compare($rows);

        $this->assertSame([
            ['line' => 2, 'message' => __('export.compare.invalid.amount')],
            ['line' => 3, 'message' => __('export.compare.invalid.date')],
            ['line' => 4, 'message' => __('export.compare.invalid.accounts')],
        ], $result['invalid']);
        $this->assertSame(count($rows) - 4, $result['equal']);
        $this->assertCount(3, $result['only_program']);
    }

    public function test_file_not_by_the_template_is_refused(): void
    {
        $rows = $this->programRows();
        $rows[0][1] = 'Нещо друго';
        $this->assertSame(__('export.compare.errors.template'), $this->compare($rows)['error']);

        $this->assertSame(__('export.compare.errors.not_xlsx'), app(ExportComparison::class)->compare(null, $this->january)['error']);
    }

    // ------------------------------------------------------------------ екранът

    private function upload(array $rows): UploadedFile
    {
        return new UploadedFile($this->accessFile($rows), 'access-export.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    public function test_screen_shows_the_differences_and_saves_nothing(): void
    {
        $rows = $this->programRows();
        $rent = $this->find($rows, '#^418/.*-408/#');
        $rows[$rent][0] = (string) ((float) $rows[$rent][0] + 10);
        $file = $this->upload($rows);
        $tables = ['ledger_entries', 'export_batches', 'export_batch_entries', 'audit_log'];
        $before = array_map(fn ($t) => DB::table($t)->count(), $tables);

        $this->get('/export/compare?batch='.$this->january->id)->assertOk()
            ->assertSee('name="file"', false)->assertSee('value="'.$this->january->id.'" selected', false);
        $this->post('/export/compare', ['batch' => $this->january->id, 'file' => $file])->assertOk()
            ->assertSee(__('export.compare.kinds.amount'))->assertSee($rows[$rent][1])
            ->assertSee(__('export.compare.equal', ['count' => count($rows) - 2]))
            ->assertSee(__('export.compare.totals'));

        $this->assertSame($before, array_map(fn ($t) => DB::table($t)->count(), $tables), 'нищо не се записва');
        $this->assertFileDoesNotExist($file->getPathname(), 'каченият файл се трие веднага');
    }

    public function test_screen_shows_reversed_rows_with_a_note(): void
    {
        $rows = $this->programRows();
        $rent = $this->find($rows, '#^418/.*-408/#');
        [$debit, $credit] = explode('-', $rows[$rent][1], 2);
        [$rows[$rent][0], $rows[$rent][1]] = [(string) -((float) $rows[$rent][0]), $credit.'-'.$debit];

        $this->post('/export/compare', ['batch' => $this->january->id, 'file' => $this->upload($rows)])->assertOk()
            ->assertSee(__('export.compare.reversed'));
    }

    public function test_screen_needs_a_batch_and_a_file(): void
    {
        $this->post('/export/compare', ['batch' => $this->january->id])->assertSessionHasErrors('file');
        $this->post('/export/compare', ['file' => $this->upload($this->programRows())])->assertSessionHasErrors('batch');
    }

    public function test_links_from_the_export_pages(): void
    {
        $this->get('/export')->assertSee('href="/export/compare"', false);
        $this->get("/export/batches/{$this->january->id}")->assertSee('href="/export/compare?batch='.$this->january->id.'"', false);
    }

    public function test_only_the_manager_and_only_the_own_company(): void
    {
        $file = $this->upload($this->programRows());
        auth()->logout();
        $this->actingAs($this->readOnlyStaff());
        $this->get('/export/compare')->assertForbidden();
        $this->post('/export/compare', ['batch' => $this->january->id, 'file' => $file])->assertForbidden();

        auth()->logout();
        $this->actingAs($this->staff([], $this->otherCompany));
        $this->get('/export/compare')->assertOk()->assertDontSee('value="'.$this->january->id.'"', false);
        $this->post('/export/compare', ['batch' => $this->january->id, 'file' => $file])->assertNotFound();
    }
}
