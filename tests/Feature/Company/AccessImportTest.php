<?php

namespace Tests\Feature\Company;

use App\Models\AccessImport;
use App\Models\AuditLog;
use App\Models\Beneficiary;
use App\Models\Broker;
use App\Models\Fund;
use App\Models\LeaseContract;
use App\Models\LedgerEntry;
use App\Models\Owner;
use App\Models\OwnerContract;
use App\Models\Property;
use App\Models\PropertyType;
use App\Models\Provider;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UtilityAccount;
use App\Support\Xlsx\XlsxWriter;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Screens\ScreenTestCase;

/**
 * Внос от Access (PROJECT.md, „Внос от Access“, решено 28–29.11.2026): екран в
 * „Фирма“ за администратора на фирмата с право „ЕГН и IBAN“; таблиците от
 * Access като .xlsx (ред 1 са заглавията); преглед с грешките в червено и
 * предупрежденията в жълто; всичко или нищо; само веднъж; „Изтрий вноса“ с код от
 * телефона, което изтрива внесеното (само докато в книгата няма записи).
 *
 * Номерата от Access се запазват. ЕГН не се внася (10 цифри се пропускат), ЕИК
 * (9 или 13 цифри) = юридическо лице. IBAN се шифрова; невалиден — без IBAN, с
 * предупреждение. Градът на имота е „София“. „Дата_Прекратяване“ е първият ден
 * без договор; „Дата_Край“ е срокът. Абонатите важат от 01.01.2026.
 *
 * Пример (само измислени данни, „днес“ е 29.11.2026):
 * - ДУ 10 (Представител, %) за № 101 и № 102: 20 %; от 01.07.2025 — 15 %, а № 102
 *   е махнат от 01.07.2025 и пак добавен от 01.10.2025 (анекси 1 и 2);
 * - ДУ 11 (Представител, фиксиран) за № 105: 300 €, от 01.02.2026 — 350 €;
 * - ДУ 12 (Представител, фиксиран) за № 103, прекратен от 01.01.2025 (неактивен);
 * - ДН 20 за № 101: 500 €, от 01.02.2026 — 550 €; ДН 21 за № 105, прекратен.
 */
class AccessImportTest extends ScreenTestCase
{
    /** Измислен IBAN с вярна контролна сума (примерът от стандарта). */
    private const IBAN = 'BG80BNBG96611020345678';

    /** Измислено ЕГН (10 цифри): не трябва да се появи никъде. */
    private const EGN = '8001010000';

    private const EGN_TENANT = '8501010000';

    private User $admin;

    /** @var array<string, array{0: list<string>, 1: list<array>}> таблиците: заглавия и редове */
    private array $tables;

    /** Числа, които във файла се записват в научен запис (както ги пише Excel). */
    private array $scientific = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-29 12:00:00'));
        $this->admin = $this->staff(['is_company_admin' => true, 'can_view_sensitive' => true]);
        $this->actingAs($this->admin);
        $this->tables = $this->defaultTables();
    }

    private function d(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date);
    }

    private function defaultTables(): array
    {
        return [
            'tblБрокери' => [['ID_Брокер', 'Име_Брокер', 'Телефон', 'Email'], [
                [1, 'Брокер Измислен', '0888000001', 'broker@example.test'],
            ]],
            'tblИмоти' => [['ID_Имот', 'Адрес', 'ID_Собственик', 'ID_Брокер', 'Тип_Имот', 'Бележка', 'Активен'], [
                [101, 'гр. София, ул. Измислена 1', 1, 1, 1, 'Бележка за имота', 1],
                [102, 'София, ул. Измислена 2', 1, null, 4, null, 1],
                [103, 'ул. Измислена 3', 2, null, 2, null, 0],
                [105, 'ж.к. Измислен, бл. 5', 2, null, 3, null, 1],
            ]],
            'tblСобственици' => [['ID_Собственик', 'Име', 'ЕГН_ЕИК', 'Адрес_ЛК', 'Телефон', 'Email', 'Бележка'], [
                [1, 'Иван Измислен', self::EGN, 'гр. София, ул. Лична 1', '0888000002', 'ivan@example.test', null],
                [2, 'Измислено ООД', '123456789', 'гр. Варна, ул. Фирмена 2', null, null, 'Фирма'],
                [3, 'Петър Без Договор', null, null, null, null, null],
                [4, 'Странен Номер', '12345', null, null, null, null],
            ]],
            'tblБенефициенти' => [['ID_Бенефициент', 'Име_Бенефициент', 'IBAN'], [
                [1, 'Иван Измислен', 'BG80 BNBG 9661 1020 3456 78'],
                [2, 'Друг Получател', 'BG00XXXX'],
            ]],
            'tblНаематели' => [['ID_Наемател', 'Име_Наемател', 'ЕГН_ЕИК', 'Адрес_ЛК', 'Телефон', 'Email', 'Бележка'], [
                [1, 'Наемател Едно', self::EGN_TENANT, 'гр. София, ул. Наемна 1', '0888000003', 'naemi@example.test', null],
                [2, 'Наемател Фирма ЕАД', '1234567890123', null, null, null, null],
            ]],
            'tblДУ' => [['ID_ДУ', 'Дата_ДУ', 'Дата_Прекратяване_ДУ', 'ID_Собственик', 'ID_Тип_ДУ', 'ID_Тип_Плащане', 'ID_Бенефициент'], [
                [10, $this->d('2025-01-01'), null, 1, 1, 2, 1],
                [11, $this->d('2025-02-01'), null, 2, 2, 1, null],
                [12, $this->d('2024-01-01'), $this->d('2025-01-01'), 2, 2, 1, null],
            ]],
            'tblДУ_Детайли' => [['ID_ДУ_Детайли', 'ID_ДУ', 'ID_Имот', 'Дата_Начало', 'Дата_Край', 'Дата_Прекратяване', 'Комисиона', 'Фиксиран_Наем', 'Активен'], [
                [1, 10, 101, $this->d('2025-01-01'), $this->d('2027-12-31'), null, 20, null, 1],
                [2, 10, 102, $this->d('2025-01-01'), null, $this->d('2025-07-01'), 20, null, 0],
                [3, 10, 101, $this->d('2025-07-01'), null, null, 15, null, 1],
                [4, 10, 102, $this->d('2025-10-01'), null, null, 15, null, 1],
                [5, 11, 105, $this->d('2025-02-01'), null, null, null, 300, 1],
                [6, 11, 105, $this->d('2026-02-01'), null, null, null, 350, 1],
                [7, 12, 103, $this->d('2024-01-01'), null, null, null, 100, 0],
            ]],
            'tblДН' => [['ID_ДН', 'Дата_ДН', 'Дата_Прекратяване_ДН', 'ID_Наемател', 'ДН_Активен'], [
                [20, $this->d('2025-02-01'), null, 1, 1],
                [21, $this->d('2025-03-01'), $this->d('2026-03-01'), 2, 0],
            ]],
            'tblДН_Детайли' => [['ID_ДН_Детайли', 'ID_ДН', 'ID_Имот', 'Дата_Начало', 'Дата_Край', 'Дата_Прекратяване', 'Наем_Сума'], [
                [1, 20, 101, $this->d('2025-02-01'), $this->d('2026-01-31'), null, 500],
                [2, 20, 101, $this->d('2026-02-01'), $this->d('2027-01-31'), null, 550],
                [3, 21, 105, $this->d('2025-03-01'), null, null, 800],
            ]],
            'tblДоставчици_Битови' => [['ID_Доставчик_Битови', 'Име_Доставчик_Битови'], [
                [1, 'Ток Измислен'],
            ]],
            // ID_Тип_Битови в tblАН_Битови сочи към tblТип_Начисление (уточнено 29.11.2026).
            'tblТип_Начисление' => [['ID_Тип_Начисление', 'Тип_Начисление'], [
                [1, 'Електроенергия'], [2, 'ОН (общи нужди)'], [3, 'Депозит'], [4, 'Вода'], [5, 'Топлофикация'],
                [6, 'Газ'], [7, 'Интернет'], [8, 'Други'], [9, 'Неустойка'], [10, 'Наем'],
            ]],
            'tblАН_Битови' => [['ID_АН', 'ID_Имот', 'ID_Доставчик_Битови', 'ID_Тип_Битови', 'АН_Битови', 'Тип_Отчитане', 'Фиксирана_Сума', 'Фонд'], [
                [1, 101, 1, 1, '0012345', 'Реално', null, null],
                [2, 105, 1, 2, '0012345-1', 'Фиксирано', 25.5, 7],
                [3, 101, null, 2, null, 'Фиксирано', 10, 7],   // същият фонд 7
                [4, 102, null, 2, null, 'Фиксирано', 5, null], // без фонд: отделен фонд, жълто
            ]],
            // Не се внасят (само се изброяват).
            'tblДепозити' => [['ID_Депозит', 'ID_ДН', 'Сума'], [[1, 20, 1000]]],
        ];
    }

    /** Променя клетка: таблица, ред (от 0), колона по заглавие. */
    private function set(string $table, int $row, string $column, mixed $value): void
    {
        $index = array_search($column, $this->tables[$table][0], true);
        $this->tables[$table][1][$row][$index] = $value;
    }

    private function addRow(string $table, array $row): void
    {
        $this->tables[$table][1][] = $row;
    }

    /** @return list<UploadedFile> */
    private function files(?array $only = null): array
    {
        $files = [];
        foreach ($this->tables as $name => [$headers, $rows]) {
            if ($only !== null && ! in_array($name, $only, true)) {
                continue;
            }
            $path = $this->tempFile();
            (new XlsxWriter)->write($path, array_merge([$headers], $rows));
            $this->writeScientific($path);
            $files[] = new UploadedFile($path, $name.'.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
        }

        return $files;
    }

    /** Сменя <v>0.08</v> с <v>8E-2</v> във вече записания файл. */
    private function writeScientific(string $path): void
    {
        if ($this->scientific === []) {
            return;
        }
        $zip = new \ZipArchive;
        $zip->open($path);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        foreach ($this->scientific as $plain => $sci) {
            $sheet = str_replace('<v>'.$plain.'</v>', '<v>'.$sci.'</v>', $sheet);
        }
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $zip->close();
    }

    private function preview(?array $files = null): \Illuminate\Testing\TestResponse
    {
        return $this->post('/company/access/preview', ['files' => $files ?? $this->files()]);
    }

    private function import(): void
    {
        $this->preview()->assertOk()->assertSessionHasNoErrors()->assertSee(__('access.confirm'));
        $this->post('/company/access/confirm')->assertRedirect('/company/access')->assertSessionHas('status');
    }

    private function code(User $user): string
    {
        return app(Google2FA::class)->getCurrentOtp(Fortify::currentEncrypter()->decrypt($user->two_factor_secret));
    }

    private function nothingSaved(): void
    {
        $this->assertSame(0, Property::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->count());
        $this->assertSame(0, Owner::query()->withoutGlobalScopes()->count());
        $this->assertSame(0, OwnerContract::query()->withoutGlobalScopes()->count());
        $this->assertSame(0, LeaseContract::query()->withoutGlobalScopes()->count());
        $this->assertSame(0, AccessImport::query()->withoutGlobalScopes()->count());
    }

    // ---------------------------------------------------------------- достъп

    public function test_screen_is_in_company_settings_for_the_admin_with_the_sensitive_right(): void
    {
        $this->get('/company')->assertSee('href="/company/access"', false);
        $this->get('/company/access')->assertOk()->assertSee('name="files[]"', false)->assertSee(__('access.title'));

        // Администратор без право „ЕГН и IBAN“, или служител с правото, но не администратор: не.
        foreach ([['is_company_admin' => true, 'can_view_sensitive' => false], ['is_company_admin' => false, 'can_view_sensitive' => true]] as $attributes) {
            $this->actingAs($this->staff($attributes));
            $this->get('/company')->assertDontSee('href="/company/access"', false);
            $this->get('/company/access')->assertForbidden();
            $this->post('/company/access/preview', ['files' => $this->files()])->assertForbidden();
            $this->post('/company/access/confirm')->assertForbidden();
            $this->post('/company/access/delete', ['code' => '123456', 'reason' => 'x'])->assertForbidden();
        }
        $this->nothingSaved();
    }

    // ---------------------------------------------------------------- прегледът

    public function test_preview_counts_everything_and_saves_nothing(): void
    {
        $this->preview()->assertOk()
            ->assertSee(__('access.counts.properties').': 4')
            ->assertSee(__('access.counts.owners').': 4')
            ->assertSee(__('access.counts.tenants').': 2')
            ->assertSee(__('access.counts.beneficiaries').': 3') // и един „самият собственик“ за ДУ 11 и 12
            ->assertSee(__('access.counts.brokers').': 1')
            ->assertSee(__('access.counts.owner_contracts').': 3')
            ->assertSee(__('access.counts.lease_contracts').': 2')
            ->assertSee(__('access.counts.providers').': 1')
            ->assertSee(__('access.counts.utility_accounts').': 4')
            ->assertSee(__('access.counts.funds').': 2')
            ->assertSee('tblДепозити')->assertSee(__('access.skipped'))
            ->assertSee(__('access.confirm'));

        $this->nothingSaved();
    }

    /** Телефон и имейл на собствениците и наемателите в журнала на вноса: само скрит вид (01.12.2026). */
    public function test_import_audit_log_has_no_open_phone_or_email(): void
    {
        $this->import();
        $json = DB::table('audit_log')->whereIn('auditable_type', ['owners', 'tenants'])->pluck('changes')->implode("\n");

        foreach (['0888000002', 'ivan@example.test', '0888000003', 'naemi@example.test'] as $raw) {
            $this->assertStringNotContainsString($raw, $json);
        }
        $this->assertStringContainsString('iv***@example.test', $json);
        $this->assertStringContainsString('***002', $json);
    }

    public function test_preview_never_shows_the_egn_or_the_iban(): void
    {
        $this->preview()->assertOk()
            ->assertDontSee(self::EGN)->assertDontSee(self::EGN_TENANT)
            ->assertDontSee(self::IBAN)->assertDontSee('BG80 BNBG')->assertDontSee('BG00XXXX');
    }

    public function test_missing_required_file_is_an_error(): void
    {
        $this->preview($this->files(['tblИмоти', 'tblСобственици']))->assertOk()
            ->assertSee(__('access.errors.missing_file', ['file' => 'tblНаематели']))
            ->assertDontSee(__('access.confirm'));
        $this->nothingSaved();
    }

    public function test_unknown_file_is_an_error(): void
    {
        $path = $this->tempFile();
        (new XlsxWriter)->write($path, [['Колона', 'Друга'], ['а', 'б']]);
        $files = array_merge($this->files(), [new UploadedFile($path, 'nqkakvo.xlsx', null, null, true)]);

        $this->preview($files)->assertOk()->assertSee(__('access.errors.unknown_file', ['file' => 'nqkakvo.xlsx']))
            ->assertDontSee(__('access.confirm'));
    }

    // ---------------------------------------------------------------- записът

    public function test_import_saves_the_registry_with_the_access_numbers(): void
    {
        $this->import();

        $p101 = Property::query()->where('number', 101)->sole();
        $this->assertSame(['София', 'ул. Измислена 1', 'Бележка за имота', null], [$p101->city, $p101->street, $p101->note, $p101->archived_at]);
        $this->assertSame('Апартамент', PropertyType::query()->find($p101->property_type_id)->name);
        $this->assertSame(1, Broker::query()->find($p101->broker_id)->number);
        $p102 = Property::query()->where('number', 102)->sole();
        $this->assertSame(['София', 'ул. Измислена 2', 'Паркомясто'], [$p102->city, $p102->street, PropertyType::query()->find($p102->property_type_id)->name]);
        $this->assertSame('ул. Измислена 3', Property::query()->where('number', 103)->sole()->street);
        $this->assertSame('ж.к. Измислен, бл. 5', Property::query()->where('number', 105)->sole()->street);
        $this->assertSame(2, PropertyType::query()->count()); // „Апартамент“ (1, 2, 3) и „Паркомясто“

        $broker = Broker::query()->sole();
        $this->assertSame([1, 'Брокер Измислен', '0888000001', 'broker@example.test'], [$broker->number, $broker->name, $broker->phone, $broker->email]);

        // Собствениците: номерата от Access; без ЕГН_ЕИК и Адрес_ЛК (01.12.2026) — нямат ЕИК, вид и адрес.
        $ivan = Owner::query()->where('number', 1)->sole();
        $this->assertSame(['Иван Измислен', '0888000002', 'ivan@example.test'], [$ivan->name, $ivan->phone, $ivan->email]);
        foreach (['street', 'eik', 'kind'] as $gone) {
            $this->assertArrayNotHasKey($gone, $ivan->getAttributes());
        }
        $this->assertSame('Фирма', Owner::query()->where('number', 2)->sole()->note);

        $tenant = Tenant::query()->where('number', 2)->sole();
        $this->assertSame(['Наемател Фирма ЕАД', 'legal', '1234567890123'], [$tenant->name, $tenant->kind->value, $tenant->eik]);
        $this->assertSame(['individual', null], [Tenant::query()->where('number', 1)->sole()->kind->value, Tenant::query()->where('number', 1)->sole()->eik]);

        // Собственици без действащ договор не се архивират.
        $this->assertNull(Owner::query()->where('number', 3)->sole()->archived_at);
        // Неактивен имот: архивиран.
        $this->assertNotNull(Property::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->where('number', 103)->sole()->archived_at);
    }

    public function test_egn_is_never_saved_anywhere(): void
    {
        $this->import();

        foreach (['owners', 'tenants', 'beneficiaries', 'audit_log', 'access_imports', 'access_import_records', 'sessions'] as $table) {
            $rows = json_encode(DB::table($table)->get(), JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString(self::EGN, $rows, $table);
            $this->assertStringNotContainsString(self::EGN_TENANT, $rows, $table);
            $this->assertStringNotContainsString(self::IBAN, $rows, $table);
        }
    }

    public function test_beneficiaries_iban_is_encrypted_and_linked_to_the_owner_by_name(): void
    {
        $this->import();

        $ivan = Beneficiary::query()->where('number', 1)->sole();
        $raw = $ivan->getRawOriginal('iban');
        $this->assertNotSame(self::IBAN, $raw);
        $this->assertSame(self::IBAN, Crypt::decryptString($raw));
        $this->assertSame(Owner::query()->where('number', 1)->value('id'), $ivan->owner_id);

        // Невалиден IBAN: без IBAN; не е свързан (няма собственик с това име).
        $other = Beneficiary::query()->where('number', 2)->sole();
        $this->assertSame([null, null], [$other->getRawOriginal('iban'), $other->owner_id]);

        // ДУ 11 и 12 са без бенефициент: един „самият собственик“ за „Измислено ООД“.
        $firm = Owner::query()->where('number', 2)->sole();
        $own = Beneficiary::query()->where('owner_id', $firm->id)->sole();
        $this->assertSame('Измислено ООД', $own->name);
        $this->assertSame(3, Beneficiary::query()->count());
    }

    public function test_invalid_iban_is_a_warning_not_an_error(): void
    {
        $this->preview()->assertOk()
            ->assertSee(__('access.warnings.iban'))
            ->assertSee('tblБенефициенти')
            ->assertSee(__('access.confirm'));
    }

    public function test_management_contracts_history_becomes_lines_and_annexes(): void
    {
        $this->import();

        $p101 = Property::query()->where('number', 101)->value('id');
        $p102 = Property::query()->where('number', 102)->value('id');
        $c10 = OwnerContract::query()->where('number', 10)->sole();
        $this->assertSame(['representative_percent', '2025-01-01', '2027-12-31', null], [$c10->type->value, $c10->signed_on->toDateString(), $c10->end_on?->toDateString(), $c10->terminated_on]);
        $this->assertSame(Owner::query()->where('number', 1)->value('id'), $c10->owner_id);

        $annexes = DB::table('owner_contract_annexes')->where('owner_contract_id', $c10->id)->orderBy('number')->get();
        $this->assertSame([[1, '2025-07-01'], [2, '2025-10-01']], $annexes->map(fn ($a) => [(int) $a->number, $a->signed_on])->all());
        $this->assertSame(__('access.annex_note'), $annexes[0]->note);

        $lines = DB::table('owner_contract_lines')->where('owner_contract_id', $c10->id)->orderBy('property_id')->orderBy('valid_from')->get()
            ->map(fn ($l) => [(int) $l->property_id, $l->valid_from, $l->valid_to, $l->annex_id ? (int) $l->annex_id : null, $l->closed_by_annex_id ? (int) $l->closed_by_annex_id : null])->all();
        $this->assertSame([
            [$p101, '2025-01-01', null, null, null],                         // 101 без промяна (процентът е на договора)
            [$p102, '2025-01-01', '2025-07-01', null, (int) $annexes[0]->id], // махнат с анекс 1
            [$p102, '2025-10-01', null, (int) $annexes[1]->id, null],         // пак добавен с анекс 2
        ], $lines);

        $commissions = DB::table('owner_contract_commissions')->where('owner_contract_id', $c10->id)->orderBy('valid_from')->get()
            ->map(fn ($c) => [$c->percent, $c->valid_from, $c->valid_to, $c->annex_id ? (int) $c->annex_id : null])->all();
        $this->assertSame([['20.00', '2025-01-01', '2025-07-01', null], ['15.00', '2025-07-01', null, (int) $annexes[0]->id]], $commissions);

        $payee = DB::table('owner_contract_payees')->where('owner_contract_id', $c10->id)->sole();
        $this->assertSame(['bank', '2025-01-01', null, Beneficiary::query()->where('number', 1)->value('id')],
            [$payee->payment_method, $payee->valid_from, $payee->valid_to, (int) $payee->beneficiary_id]);

        // ДУ 11: фиксирана сума, променена с анекс; в брой, на „самия собственик“.
        $c11 = OwnerContract::query()->where('number', 11)->sole();
        $annex = DB::table('owner_contract_annexes')->where('owner_contract_id', $c11->id)->sole();
        $this->assertSame([1, '2026-02-01'], [(int) $annex->number, $annex->signed_on]);
        $this->assertSame([['300.00', '2025-02-01', '2026-02-01', null], ['350.00', '2026-02-01', null, (int) $annex->id]],
            DB::table('owner_contract_lines')->where('owner_contract_id', $c11->id)->orderBy('valid_from')->get()
                ->map(fn ($l) => [$l->fixed_amount, $l->valid_from, $l->valid_to, $l->annex_id ? (int) $l->annex_id : null])->all());
        $this->assertSame('cash', DB::table('owner_contract_payees')->where('owner_contract_id', $c11->id)->value('payment_method'));
        $this->assertSame(0, DB::table('owner_contract_commissions')->where('owner_contract_id', $c11->id)->count());

        // ДУ 12: прекратен; не е архивиран (архив значи „грешно въведен“).
        $c12 = OwnerContract::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->where('number', 12)->sole();
        $this->assertSame(['2025-01-01', null], [$c12->terminated_on->toDateString(), $c12->archived_at]);
    }

    public function test_lease_contracts_history_becomes_lines_and_annexes(): void
    {
        $this->import();

        $c20 = LeaseContract::query()->where('number', 20)->sole();
        $this->assertSame([Tenant::query()->where('number', 1)->value('id'), '2025-02-01', '2027-01-31', null],
            [$c20->tenant_id, $c20->signed_on->toDateString(), $c20->end_on?->toDateString(), $c20->terminated_on]);
        $annex = DB::table('lease_contract_annexes')->where('lease_contract_id', $c20->id)->sole();
        $this->assertSame([1, '2026-02-01', __('access.annex_note')], [(int) $annex->number, $annex->signed_on, $annex->note]);
        $this->assertSame([['500.00', '0.00', '2025-02-01', '2026-02-01', null], ['550.00', '0.00', '2026-02-01', null, (int) $annex->id]],
            DB::table('lease_contract_lines')->where('lease_contract_id', $c20->id)->orderBy('valid_from')->get()
                ->map(fn ($l) => [$l->rent, $l->deposit, $l->valid_from, $l->valid_to, $l->annex_id ? (int) $l->annex_id : null])->all());

        $c21 = LeaseContract::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->where('number', 21)->sole();
        $this->assertSame(['2026-03-01', null], [$c21->terminated_on->toDateString(), $c21->archived_at]);
    }

    public function test_utility_accounts_providers_and_funds(): void
    {
        $this->import();

        $provider = Provider::query()->sole();
        $this->assertSame(['Ток Измислен', 'Ток Измислен', null], [$provider->name, $provider->epay_name, $provider->easypay_name]);

        $actual = UtilityAccount::query()->where('number', '0012345')->sole();
        $this->assertSame(['0012345', '12345', 'electricity', 'actual', '2026-01-01', null, $provider->id],
            [$actual->number, $actual->number_key, $actual->kind->value, $actual->billing->value, $actual->valid_from->toDateString(), $actual->fund_id, $actual->provider_id]);
        $this->assertSame([[Property::query()->where('number', 101)->value('id'), '100.00']],
            DB::table('utility_account_properties')->where('utility_account_id', $actual->id)->get()->map(fn ($r) => [(int) $r->property_id, $r->share])->all());

        // Общият абонат („-1“) се внася, както е.
        $fixed = UtilityAccount::query()->where('number', '0012345-1')->sole();
        $this->assertSame(['common', 'fixed', '25.50'], [$fixed->kind->value, $fixed->billing->value, $fixed->fixed_amount]);
    }

    /** Фиксиран абонат може да е без абонатен номер, ако има сума и фонд (уточнено 29.11.2026). */
    public function test_fixed_account_without_number_is_accepted(): void
    {
        $this->set('tblАН_Битови', 1, 'АН_Битови', null); // фиксиран, 25,50 €, фонд 7
        $this->set('tblАН_Битови', 1, 'ID_Доставчик_Битови', null);

        $this->preview()->assertOk()->assertDontSee('class="issue error"', false)->assertSee(__('access.confirm'));
        $this->post('/company/access/confirm')->assertRedirect('/company/access');

        $fixed = UtilityAccount::query()->where('billing', 'fixed')->where('fixed_amount', '25.50')->sole();
        $this->assertSame([null, null, null, 'common'], [$fixed->number, $fixed->number_key, $fixed->provider_id, $fixed->kind->value]);
        $this->assertSame(7, (int) DB::table('funds')->where('id', $fixed->fund_id)->value('number'));
    }

    public function test_actual_account_without_number_is_an_error(): void
    {
        $this->set('tblАН_Битови', 0, 'АН_Битови', null); // реален

        $this->preview()->assertOk()->assertSee('class="issue error"', false)->assertDontSee(__('access.confirm'))
            ->assertSeeInOrder(['tblАН_Битови', 'АН_Битови', __('access.errors.required')]);
        $this->post('/company/access/confirm')->assertSessionHasErrors();
        $this->assertSame(0, UtilityAccount::query()->count());
    }

    /** Колоната „Фонд“ = номерът на фонда (аналитиката 406/N); еднаквият номер е един фонд с всичките имоти. */
    public function test_accounts_with_the_same_fund_number_share_one_fund(): void
    {
        $this->import();

        $id = fn (int $number) => Property::query()->where('number', $number)->value('id');
        $fund = Fund::query()->where('number', 7)->sole();
        $this->assertSame('Фонд 7', $fund->name);
        $this->assertEqualsCanonicalizing([$id(101), $id(105)], DB::table('fund_properties')->where('fund_id', $fund->id)->pluck('property_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(2, UtilityAccount::query()->where('fund_id', $fund->id)->count());

        // Без номер: отделен фонд със следващия номер, със своя имот.
        $alone = Fund::query()->where('number', 8)->sole();
        $this->assertSame('Фонд 8', $alone->name);
        $this->assertSame([$id(102)], DB::table('fund_properties')->where('fund_id', $alone->id)->pluck('property_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(2, Fund::query()->count());
    }

    public function test_fixed_account_without_fund_number_is_a_warning(): void
    {
        $this->preview()->assertOk()->assertSee(__('access.warnings.fund_missing'))->assertSee(__('access.confirm'));
    }

    public function test_real_account_with_fund_number_is_paid_from_the_fund(): void
    {
        $this->addRow('tblАН_Битови', [5, 105, 1, 1, '0099999', 'Реално', null, 7]);
        $this->import();

        $account = UtilityAccount::query()->where('number', '0099999')->sole();
        $this->assertSame([true, Fund::query()->where('number', 7)->value('id')], [$account->paid_from_fund, $account->fund_id]);
        $this->assertNull(DB::table('utility_account_properties')->where('utility_account_id', $account->id)->value('share'));
    }

    public function test_fund_number_taken_or_invalid_is_an_error(): void
    {
        DB::table('funds')->insert(['company_id' => $this->company->id, 'number' => 7, 'name' => 'Измислен фонд', 'created_at' => now(), 'updated_at' => now()]);
        $this->preview()->assertOk()->assertSee(__('access.errors.taken', ['number' => 7]))->assertDontSee(__('access.confirm'));

        DB::table('funds')->delete();
        $this->set('tblАН_Битови', 1, 'Фонд', 'седем');
        $this->preview()->assertOk()->assertSee(__('access.errors.number'))->assertDontSee(__('access.confirm'));
    }

    public function test_utility_types_file_is_required(): void
    {
        foreach ([0, 1, 2, 3] as $row) {
            $this->set('tblАН_Битови', $row, 'ID_Тип_Битови', 'Електроенергия');
        }
        $files = $this->files(array_values(array_diff(array_keys($this->tables), ['tblТип_Начисление'])));
        $this->preview($files)->assertOk()->assertSee(__('access.errors.missing_file', ['file' => 'tblТип_Начисление']))->assertDontSee(__('access.confirm'));
    }

    public function test_utility_type_comes_from_the_charge_types_table(): void
    {
        $kinds = [1 => 'electricity', 4 => 'water', 5 => 'heating', 6 => 'gas', 7 => 'internet', 2 => 'common', 8 => 'other'];
        foreach (array_keys($kinds) as $id) {
            $this->set('tblАН_Битови', 0, 'ID_Тип_Битови', $id);
            $this->preview()->assertOk()->assertDontSee('class="issue error"', false)->assertSee(__('access.confirm'));
        }

        $this->set('tblАН_Битови', 0, 'ID_Тип_Битови', 5);
        $this->import();
        $this->assertSame('heating', UtilityAccount::query()->where('number', '0012345')->sole()->kind->value);
    }

    public function test_old_utility_types_table_is_only_listed(): void
    {
        $this->tables['tblТип_Битови'] = [['ID_Тип_Битови', 'Тип_Битови'], [[1, 'Нещо (измислено)']]];

        $this->preview()->assertOk()->assertSee('tblТип_Битови')->assertSee(__('access.skipped'))
            ->assertDontSee('class="issue error"', false)->assertSee(__('access.confirm'));
    }

    public function test_unknown_charge_type_number_is_an_error(): void
    {
        $this->set('tblАН_Битови', 0, 'ID_Тип_Битови', 99);
        $this->assertError(__('access.errors.not_found', ['number' => 99, 'file' => 'tblТип_Начисление']));
    }

    // ---------------------------------------------------------------- адресът

    public function test_address_up_to_255_characters_goes_to_the_street(): void
    {
        $long = str_repeat('а', 255);
        $this->set('tblИмоти', 0, 'Адрес', 'гр. София, '.$long);
        $this->import();

        $property = Property::query()->where('number', 101)->sole();
        $this->assertSame([$long, 'Бележка за имота'], [$property->street, $property->note]);
    }

    public function test_longer_address_is_an_error_and_never_goes_to_the_note(): void
    {
        $this->set('tblИмоти', 0, 'Адрес', str_repeat('а', 256));
        $this->assertError(__('access.errors.too_long', ['max' => 255]));
    }

    /** Адрес_ЛК не се внася и не е нужен (PROJECT.md, т. 8, 01.12.2026): дълъг адрес не е грешка, файл без колоната се приема. */
    public function test_personal_address_is_not_imported_and_not_required(): void
    {
        $this->set('tblНаематели', 0, 'Адрес_ЛК', str_repeat('б', 300));
        $this->import();
        $this->assertSame('Наемател Едно', Tenant::query()->where('number', 1)->value('name'));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('tenants', 'street'));
    }

    public function test_file_without_the_personal_address_column_is_accepted(): void
    {
        foreach (['tblСобственици', 'tblНаематели'] as $table) {
            $index = array_search('Адрес_ЛК', $this->tables[$table][0], true);
            array_splice($this->tables[$table][0], $index, 1);
            foreach ($this->tables[$table][1] as &$row) {
                array_splice($row, $index, 1);
            }
            unset($row);
        }
        $this->import();
        $this->assertSame(4, Owner::query()->count());
        $this->assertSame(2, Tenant::query()->count());
    }

    /** ЕГН_ЕИК е попълнена само при фирмите (01.12.2026): ЕГН (10 цифри) вече е предупреждение, без стойността. */
    public function test_egn_in_the_tenants_file_is_a_warning_and_is_not_imported(): void
    {
        $this->preview()->assertOk()->assertSee(__('access.warnings.eik'))
            ->assertDontSee(self::EGN)->assertDontSee(self::EGN_TENANT)->assertSee(__('access.confirm'));

        $this->set('tblНаематели', 0, 'ЕГН_ЕИК', null);
        $this->preview()->assertOk()->assertDontSee(__('access.warnings.eik'));
    }

    /** ЕГН_ЕИК в tblСобственици не се чете (01.12.2026): нито ЕГН, нито странна стойност дават предупреждение; колоната не е нужна. */
    public function test_owners_egn_eik_column_is_not_read_and_not_required(): void
    {
        $this->set('tblНаематели', 0, 'ЕГН_ЕИК', null);
        $this->preview()->assertOk()->assertDontSee(__('access.warnings.eik')); // в собствениците има ЕГН, ЕИК и „12345“

        $index = array_search('ЕГН_ЕИК', $this->tables['tblСобственици'][0], true);
        array_splice($this->tables['tblСобственици'][0], $index, 1);
        foreach ($this->tables['tblСобственици'][1] as &$row) {
            array_splice($row, $index, 1);
        }
        unset($row);
        $this->import();
        $this->assertSame(4, Owner::query()->count());
    }

    // ---------------------------------------------------------------- анексите

    /** Анексите на договор за наем: номер и дата. */
    private function leaseAnnexes(int $number): array
    {
        $id = LeaseContract::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->where('number', $number)->value('id');

        return DB::table('lease_contract_annexes')->where('lease_contract_id', $id)->orderBy('number')->get()
            ->map(fn ($a) => [(int) $a->number, $a->signed_on])->all();
    }

    /** Редовете на договор за наем: имот, наем, от, до, анекс, махнат с анекс (номер на анекса). */
    private function leaseLines(int $number): array
    {
        $id = LeaseContract::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->where('number', $number)->value('id');
        $annexes = DB::table('lease_contract_annexes')->where('lease_contract_id', $id)->pluck('number', 'id');
        $property = fn ($pid) => (int) Property::query()->withoutGlobalScopes()->whereKey($pid)->value('number');

        return DB::table('lease_contract_lines')->where('lease_contract_id', $id)->orderBy('property_id')->orderBy('valid_from')->get()
            ->map(fn ($l) => [$property($l->property_id), $l->rent, $l->valid_from, $l->valid_to,
                $l->annex_id ? (int) $annexes[$l->annex_id] : null, $l->closed_by_annex_id ? (int) $annexes[$l->closed_by_annex_id] : null])->all();
    }

    /** Пример: наем 400 до 01.10 (прекратяване = 01.10), 450 от 01.10 — една промяна, един анекс. */
    public function test_row_ending_and_next_starting_the_same_day_is_one_change_and_one_annex(): void
    {
        $this->addRow('tblДН', [22, $this->d('2026-03-01'), null, 1, 1]);
        $this->addRow('tblДН_Детайли', [4, 22, 105, $this->d('2026-03-01'), null, $this->d('2026-10-01'), 400]);
        $this->addRow('tblДН_Детайли', [5, 22, 105, $this->d('2026-10-01'), null, null, 450]);
        $this->import();

        $this->assertSame([[1, '2026-10-01']], $this->leaseAnnexes(22));
        $this->assertSame([[105, '400.00', '2026-03-01', '2026-10-01', null, null], [105, '450.00', '2026-10-01', null, 1, null]], $this->leaseLines(22));
    }

    public function test_same_day_change_in_a_management_contract_is_one_annex(): void
    {
        $this->set('tblДУ_Детайли', 4, 'Дата_Прекратяване', $this->d('2026-02-01')); // 300 до 01.02.2026, 350 от 01.02.2026
        $this->import();

        $c11 = OwnerContract::query()->where('number', 11)->value('id');
        $annex = DB::table('owner_contract_annexes')->where('owner_contract_id', $c11)->sole();
        $this->assertSame('2026-02-01', $annex->signed_on);
        $this->assertSame([['300.00', '2026-02-01', null, null], ['350.00', null, (int) $annex->id, null]],
            DB::table('owner_contract_lines')->where('owner_contract_id', $c11)->orderBy('valid_from')->get()
                ->map(fn ($l) => [$l->fixed_amount, $l->valid_to, $l->annex_id ? (int) $l->annex_id : null, $l->closed_by_annex_id])->all());
    }

    public function test_all_changes_of_a_contract_on_one_date_are_one_annex(): void
    {
        // Два имота с нов наем от 01.10.2026, единият с прекратяване = 01.10, другият без.
        $this->addRow('tblДН', [22, $this->d('2026-03-01'), null, 1, 1]);
        $this->addRow('tblДН_Детайли', [4, 22, 105, $this->d('2026-03-01'), null, $this->d('2026-10-01'), 400]);
        $this->addRow('tblДН_Детайли', [5, 22, 105, $this->d('2026-10-01'), null, null, 450]);
        $this->addRow('tblДН_Детайли', [6, 22, 102, $this->d('2026-03-01'), null, null, 100]);
        $this->addRow('tblДН_Детайли', [7, 22, 102, $this->d('2026-10-01'), null, null, 120]);
        $this->import();

        $this->assertSame([[1, '2026-10-01']], $this->leaseAnnexes(22));
        $this->assertSame([
            [102, '100.00', '2026-03-01', '2026-10-01', null, null], [102, '120.00', '2026-10-01', null, 1, null],
            [105, '400.00', '2026-03-01', '2026-10-01', null, null], [105, '450.00', '2026-10-01', null, 1, null],
        ], $this->leaseLines(22));
    }

    public function test_two_annexes_only_when_the_property_was_without_contract_for_a_day(): void
    {
        // Прекратяване 30.09 (30.09 е първият ден без договор), нов ред от 01.10: един ден без договор.
        $this->addRow('tblДН', [22, $this->d('2026-03-01'), null, 1, 1]);
        $this->addRow('tblДН_Детайли', [4, 22, 105, $this->d('2026-03-01'), null, $this->d('2026-09-30'), 400]);
        $this->addRow('tblДН_Детайли', [5, 22, 105, $this->d('2026-10-01'), null, null, 450]);
        $this->import();

        $this->assertSame([[1, '2026-09-30'], [2, '2026-10-01']], $this->leaseAnnexes(22));
        $this->assertSame([[105, '400.00', '2026-03-01', '2026-09-30', null, 1], [105, '450.00', '2026-10-01', null, 2, null]], $this->leaseLines(22));
    }

    public function test_same_rent_on_the_same_day_is_no_annex(): void
    {
        $this->addRow('tblДН', [22, $this->d('2026-03-01'), null, 1, 1]);
        $this->addRow('tblДН_Детайли', [4, 22, 105, $this->d('2026-03-01'), null, $this->d('2026-10-01'), 400]);
        $this->addRow('tblДН_Детайли', [5, 22, 105, $this->d('2026-10-01'), null, null, 400]);
        $this->import();

        $this->assertSame([], $this->leaseAnnexes(22));
        $this->assertSame([[105, '400.00', '2026-03-01', null, null, null]], $this->leaseLines(22));
    }

    public function test_the_next_property_takes_the_smallest_free_number_and_the_others_the_next(): void
    {
        $this->import();

        // Празнините в Access (1…100, 104) не са резервирани: новият имот взема най-малкия свободен.
        $this->assertSame(1, $this->record(Property::class)->number);
        $this->assertSame(104, $this->record(Property::class, ['number' => 104])->number);
        // Собствениците (и другите): следващият след най-големия.
        $this->assertSame(5, $this->record(Owner::class)->number);
    }

    public function test_import_is_in_the_journal(): void
    {
        $this->import();

        $import = AccessImport::query()->sole();
        $this->assertSame($this->admin->id, $import->created_by);
        $this->assertSame(4, $import->counts['properties']);
        $entry = AuditLog::query()->where('auditable_type', 'properties')->where('event', 'created')->first();
        $this->assertSame($this->admin->id, $entry->user_id);
        $iban = AuditLog::query()->where('auditable_type', 'beneficiaries')->get()->firstWhere(fn ($e) => isset($e->changes['iban']));
        $this->assertSame('[скрито]', $iban->changes['iban']['new']);
    }

    // ---------------------------------------------------------------- грешките (червено)

    /** Прегледът показва грешката, бутонът за запис го няма, а потвърждаване не записва нищо. */
    private function assertError(string $message): void
    {
        $this->preview()->assertOk()->assertSee($message)->assertSee('class="issue error"', false)->assertDontSee(__('access.confirm'));
        $this->post('/company/access/confirm')->assertSessionHasErrors();
        $this->nothingSaved();
    }

    public function test_different_commissions_at_the_same_time_are_an_error(): void
    {
        $this->set('tblДУ_Детайли', 3, 'Комисиона', 18); // № 102 от 01.10.2025 с 18 %, а № 101 е с 15 %
        $this->assertError(__('access.errors.commission_differs', ['date' => '01.10.2025']));
    }

    public function test_percent_contract_without_commission_is_an_error(): void
    {
        $this->set('tblДУ_Детайли', 0, 'Комисиона', null);
        $this->assertError(__('access.errors.commission'));
    }

    public function test_inactive_contract_without_termination_is_an_error(): void
    {
        $this->set('tblДН', 1, 'Дата_Прекратяване_ДН', null); // ДН 21 е неактивен
        $this->assertError(__('access.errors.inactive_without_termination'));
    }

    public function test_inactive_management_contract_without_termination_is_an_error(): void
    {
        $this->set('tblДУ', 2, 'Дата_Прекратяване_ДУ', null); // ДУ 12: всички редове са неактивни
        $this->assertError(__('access.errors.inactive_without_termination'));
    }

    public function test_unknown_codes_are_errors(): void
    {
        foreach ([['tblДУ', 0, 'ID_Тип_ДУ', 7], ['tblДУ', 0, 'ID_Тип_Плащане', 3], ['tblИмоти', 0, 'Тип_Имот', 9],
            ['tblАН_Битови', 0, 'Тип_Отчитане', 'Друго']] as [$table, $row, $column, $value]) {
            $this->tables = $this->defaultTables();
            $this->set($table, $row, $column, $value);
            $this->assertError(__('access.errors.unknown_code', ['column' => $column]));
        }
    }

    public function test_deposit_penalty_or_rent_as_utility_type_is_an_error(): void
    {
        foreach ([3 => 'Депозит', 9 => 'Неустойка', 10 => 'Наем'] as $id => $name) {
            $this->set('tblАН_Битови', 0, 'ID_Тип_Битови', $id);
            $this->assertError(__('access.errors.utility_kind', ['name' => $name]));
        }
    }

    public function test_property_in_two_contracts_at_once_is_an_error(): void
    {
        $this->addRow('tblДУ_Детайли', [8, 11, 101, $this->d('2026-01-01'), null, null, null, 100, 1]);
        $this->assertError(__('access.errors.overlap', ['number' => 101]));
    }

    public function test_overlapping_rows_in_one_contract_are_an_error(): void
    {
        $this->set('tblДН_Детайли', 0, 'Дата_Прекратяване', $this->d('2026-03-01')); // след началото на следващия ред
        $this->assertError(__('access.errors.rows_overlap', ['number' => 101]));
    }

    /** Видът на собственика се вижда само от типа на договора (01.12.2026): няма проверка срещу ЕГН_ЕИК. */
    public function test_sublease_type_is_taken_as_it_is(): void
    {
        $this->set('tblДУ', 1, 'ID_Тип_ДУ', 3); // Преотдаване, физическо лице; в ЕГН_ЕИК на собственика има ЕИК
        $this->import();
        $this->assertSame(\App\Enums\OwnerContractType::SubleaseIndividual, OwnerContract::query()->where('number', 11)->sole()->type);
    }

    public function test_missing_links_are_errors(): void
    {
        foreach ([['tblДУ_Детайли', 0, 'ID_Имот', 999, 'tblИмоти'], ['tblДН', 0, 'ID_Наемател', 999, 'tblНаематели'],
            ['tblДУ', 0, 'ID_Бенефициент', 999, 'tblБенефициенти'], ['tblИмоти', 0, 'ID_Брокер', 999, 'tblБрокери']] as [$table, $row, $column, $value, $target]) {
            $this->tables = $this->defaultTables();
            $this->set($table, $row, $column, $value);
            $this->assertError(__('access.errors.not_found', ['number' => 999, 'file' => $target]));
        }
    }

    public function test_duplicate_numbers_are_errors(): void
    {
        $this->addRow('tblНаематели', [2, 'Още Един', null, null, null, null, null]);
        $this->assertError(__('access.errors.duplicate', ['number' => 2]));
    }

    public function test_bad_dates_and_amounts_are_errors(): void
    {
        $this->set('tblДН_Детайли', 0, 'Дата_Начало', '31.02.2025');
        $this->assertError(__('access.errors.date'));
        $this->tables = $this->defaultTables();
        $this->set('tblДН_Детайли', 0, 'Наем_Сума', 'петстотин');
        $this->assertError(__('access.errors.amount'));
    }

    public function test_error_shows_file_row_and_column(): void
    {
        $this->set('tblДН', 1, 'Дата_Прекратяване_ДН', null);
        $this->preview()->assertOk()->assertSeeInOrder(['tblДН', '3', 'Дата_Прекратяване_ДН', __('access.errors.inactive_without_termination')]);
    }

    public function test_number_already_taken_in_the_company_is_an_error(): void
    {
        $this->record(Property::class, ['number' => 101]);
        $this->preview()->assertOk()->assertSee(__('access.errors.taken', ['number' => 101]))->assertDontSee(__('access.confirm'));
    }

    public function test_dates_as_text_are_read_too(): void
    {
        $this->set('tblДУ', 0, 'Дата_ДУ', '01.01.2025');
        $this->set('tblДУ_Детайли', 0, 'Дата_Начало', '01.01.2025 00:00:00');
        $this->import();
        $this->assertSame('2025-01-01', OwnerContract::query()->where('number', 10)->sole()->signed_on->toDateString());
    }

    public function test_commission_as_fraction_is_read_as_percent(): void
    {
        foreach ([0, 1] as $row) {
            $this->set('tblДУ_Детайли', $row, 'Комисиона', 0.2);
        }
        $this->import();
        $this->assertSame('20.00', DB::table('owner_contract_commissions')->orderBy('valid_from')->value('percent'));
    }

    /**
     * Access пази числата с ниска точност (02.12.2026): 0.0799999982118607 е 8 %,
     * 549.9999847 е 550,00 €. Закръгля се до 2 знака преди проверките и записа.
     */
    public function test_low_precision_numbers_from_access_are_rounded(): void
    {
        $this->setLowPrecision();
        $this->import();
        $this->assertLowPrecisionRounded();
    }

    /** Excel пише такива числа и в научен запис (7.9999998211860657E-2), както идват от Access. */
    public function test_low_precision_numbers_in_scientific_notation_are_read(): void
    {
        $this->setLowPrecision();
        $this->scientific = [
            '0.0799999982118607' => '7.9999998211860657E-2',
            '549.9999847' => '5.499999847E2',
            '349.9999847' => '3.499999847E2',
            '25.4999999' => '2.54999999E1',
        ];
        $this->import();
        $this->assertLowPrecisionRounded();
    }

    private function setLowPrecision(): void
    {
        foreach ([0, 1] as $row) {
            $this->set('tblДУ_Детайли', $row, 'Комисиона', 0.0799999982118607);
        }
        $this->set('tblДУ_Детайли', 5, 'Фиксиран_Наем', 349.9999847);
        $this->set('tblДН_Детайли', 1, 'Наем_Сума', 549.9999847);
        $this->set('tblАН_Битови', 1, 'Фиксирана_Сума', 25.4999999);
    }

    private function assertLowPrecisionRounded(): void
    {
        $c10 = OwnerContract::query()->where('number', 10)->sole();
        $this->assertSame('8.00', DB::table('owner_contract_commissions')->where('owner_contract_id', $c10->id)->orderBy('valid_from')->value('percent'));
        $c11 = OwnerContract::query()->where('number', 11)->sole();
        $this->assertSame(['300.00', '350.00'], DB::table('owner_contract_lines')->where('owner_contract_id', $c11->id)->orderBy('valid_from')->pluck('fixed_amount')->all());
        $c20 = LeaseContract::query()->where('number', 20)->sole();
        $this->assertSame(['500.00', '550.00'], DB::table('lease_contract_lines')->where('lease_contract_id', $c20->id)->orderBy('valid_from')->pluck('rent')->all());
        $this->assertSame('25.50', UtilityAccount::query()->where('number', '0012345-1')->sole()->fixed_amount);
    }

    // ---------------------------------------------------------------- предупреждения (жълто)

    public function test_warnings_do_not_stop_the_import(): void
    {
        $this->preview()->assertOk()
            ->assertSee(__('access.warnings.eik'))
            ->assertDontSee('12345</', false) // стойността не се показва (може да е сгрешено ЕГН)
            ->assertSee('class="issue warning"', false)
            ->assertSee(__('access.confirm'));
    }

    public function test_property_owner_differing_from_the_contract_is_a_warning(): void
    {
        $this->set('tblИмоти', 0, 'ID_Собственик', 2);
        $this->preview()->assertOk()->assertSee(__('access.warnings.property_owner', ['number' => 101]))->assertSee(__('access.confirm'));
    }

    // ---------------------------------------------------------------- само веднъж и „Изтрий вноса“

    public function test_import_only_once(): void
    {
        $this->import();
        $this->get('/company/access')->assertOk()->assertSee(__('access.delete.title'))->assertDontSee('name="files[]"', false);
        // Вносът не пише в книгата: не е „сторно“, а „Изтрий вноса“ (29.11.2026).
        $this->get('/company/access')->assertSee('Изтрий вноса')->assertDontSee('торн');
        $this->get('/company')->assertDontSee('торн');
        $this->preview()->assertSessionHasErrors('files');
        $this->assertSame(1, AccessImport::query()->count());
    }

    public function test_import_refused_when_the_ledger_has_entries(): void
    {
        $this->bookSomething();
        $this->preview()->assertSessionHasErrors('files');
    }

    public function test_deleting_the_import_removes_everything_and_allows_a_new_import(): void
    {
        $this->import();
        $before = DB::table('audit_log')->count();

        $this->post('/company/access/delete', ['code' => $this->code($this->admin), 'reason' => 'Грешен файл (измислено)'])
            ->assertRedirect('/company/access')->assertSessionHas('status');

        foreach (['properties', 'owners', 'tenants', 'beneficiaries', 'brokers', 'property_types', 'owner_contracts', 'owner_contract_lines',
            'owner_contract_annexes', 'owner_contract_commissions', 'owner_contract_payees', 'lease_contracts', 'lease_contract_lines',
            'lease_contract_annexes', 'providers', 'utility_accounts', 'utility_account_properties', 'funds', 'fund_properties'] as $table) {
            $this->assertSame(0, DB::table($table)->where('company_id', $this->company->id)->count(), $table);
        }
        $deletion = AccessImport::query()->whereNotNull('deleted_import_id')->sole();
        $this->assertSame('Грешен файл (измислено)', $deletion->reason);
        $this->assertGreaterThan($before, DB::table('audit_log')->count()); // журналът остава и се допълва

        $this->import();
        $this->assertSame(101, Property::query()->where('number', 101)->value('number'));
        $this->assertSame(3, AccessImport::query()->count());
    }

    public function test_deleting_needs_a_valid_code_and_a_reason(): void
    {
        $this->import();
        $this->post('/company/access/delete', ['code' => '000000', 'reason' => 'x'])->assertSessionHasErrors('code');
        $this->post('/company/access/delete', ['code' => $this->code($this->admin), 'reason' => ''])->assertSessionHasErrors('reason');
        $this->assertSame(1, Property::query()->where('number', 101)->count());
    }

    public function test_deleting_refused_when_the_ledger_has_entries(): void
    {
        $this->import();
        // Записът в книгата е по нов договор, не по внесен: внесеното не е свързано с него, но книгата вече не е празна.
        $this->bookSomething(fresh: true);
        $this->post('/company/access/delete', ['code' => $this->code($this->admin), 'reason' => 'x'])
            ->assertSessionHasErrors(['reason' => __('access.errors.ledger_delete')]);
        $this->assertSame(1, Property::query()->where('number', 101)->count());
    }

    /** Един запис в книгата на фирмата (например издаден месец). */
    private function bookSomething(bool $fresh = false): void
    {
        $property = ($fresh ? null : Property::query()->first()) ?? $this->record(Property::class, ['number' => 900]);
        $tenant = ($fresh ? null : Tenant::query()->first()) ?? $this->record(Tenant::class, ['number' => 900]);
        $lease = ($fresh ? null : LeaseContract::query()->first()) ?? app(\App\Services\LeaseContractService::class)->create([
            'tenant_id' => $tenant->id, 'signed_on' => '2026-01-01', 'lines' => [['property_id' => $property->id, 'rent' => '100']]]);
        \App\Services\Charges\Ledger::book(CarbonImmutable::parse('2026-11-01'), \App\Enums\LedgerKind::Manual, [
            'account' => \App\Enums\LedgerAccount::Tenant, 'type' => \App\Enums\ChargeType::Rent, 'lease_contract_id' => $lease->id,
            'tenant_id' => $lease->tenant_id, 'property_id' => $lease->lines()->value('property_id'), 'reason' => 'Измислено',
        ], 1000);
        $this->assertTrue(LedgerEntry::query()->exists());
    }

    // ---------------------------------------------------------------- фирма A и фирма B

    public function test_company_b_does_not_see_or_touch_company_a_import(): void
    {
        $this->import();

        \Illuminate\Support\Facades\Auth::forgetUser(); // служителят на фирма B се създава без влязъл служител на A
        $other = $this->staff(['is_company_admin' => true, 'can_view_sensitive' => true], $this->otherCompany);
        $this->assertSame($this->otherCompany->id, $other->company_id);
        $this->actingAs($other);
        $this->assertSame(0, Property::query()->count());
        $this->assertSame(0, AccessImport::query()->count());
        $this->get('/company/access')->assertOk()->assertSee('name="files[]"', false)->assertDontSee(__('access.delete.title'));
        $this->post('/company/access/delete', ['code' => $this->code($other), 'reason' => 'x'])->assertSessionHasErrors('reason');
        $this->assertSame(4, Property::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->count());

        // Фирма B внася същите номера отделно.
        $this->import();
        $this->assertSame(4, Property::query()->count());
        $this->assertSame([$this->otherCompany->id], Property::query()->pluck('company_id')->unique()->values()->all());
        $this->assertSame(4, Property::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->count());
    }
}
