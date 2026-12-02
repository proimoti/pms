<?php

namespace App\Services\Access;

use App\Enums\OwnerContractType;
use App\Enums\PaymentMethod;
use App\Support\BgDate;
use App\Support\Iban;
use App\Support\Xlsx\XlsxReader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Проверява прочетените таблици от Access и подготвя какво ще се създаде
 * (PROJECT.md, „Внос от Access“, 28–29.11.2026). Нищо не записва. Грешките
 * (червено) спират вноса; предупрежденията (жълто) не. В съобщенията няма
 * ЕГН, IBAN или стойности от редовете — само файл, ред, колона и номер.
 *
 * Правилата накратко:
 * - номерата от Access се запазват (имот, собственик, наемател, бенефициент,
 *   брокер → отговорно лице, договор за управление, договор за наем);
 * - наематели: ЕГН_ЕИК е попълнена само при фирмите (01.12.2026): 9 или 13
 *   цифри = юридическо лице с ЕИК; друго (и ЕГН) = физическо лице, стойността
 *   не се внася (жълто); собственици: ЕГН_ЕИК не се чете (нямат ЕИК и вид —
 *   вижда се от типа на договора); Адрес_ЛК не се внася и не е нужна;
 * - адрес на имот: град „София“, от началото се маха „София“ / „гр. София“;
 * - редовете от детайлите за един имот в един договор, подредени по
 *   Дата_Начало: първият е редът на договора, промяна (сума) е анекс от
 *   датата, Дата_Прекратяване на ред маха имота (анекс), а нов ред след
 *   прекъсване го добавя пак (анекс). Дата_Прекратяване е първият ден без
 *   договор; Дата_Край е срокът (най-късната става срок на договора);
 * - комисионата е една за договора: еднаква за всички имоти към всяка дата
 *   (иначе червено); смяна = анекс;
 * - кодове: tblТип_ДУ 1–5, tblТип_Плащане 1–2, Тип_Имот 1–3 = Апартамент,
 *   4 = Паркомясто; непознат код е червено;
 * - абонатите важат от 01.01.2026; колоната „Фонд“ е номерът на фонда (виж funds()).
 */
final class AccessPlan
{
    public const UTILITIES_FROM = '2026-01-01';

    private const OWNER_TYPES = [1 => OwnerContractType::RepresentativePercent, 2 => OwnerContractType::RepresentativeFixed,
        3 => OwnerContractType::SubleaseIndividual, 4 => OwnerContractType::SubleaseLegal, 5 => OwnerContractType::Own];

    private const PAYMENT_METHODS = [1 => PaymentMethod::Cash, 2 => PaymentMethod::Bank];

    private const PROPERTY_TYPES = [1 => 'Апартамент', 2 => 'Апартамент', 3 => 'Апартамент', 4 => 'Паркомясто'];

    private int $companyId;

    private string $today;

    /** @var array<string, array{file: string, headers: list<string>, rows: list<array>}> */
    private array $tables = [];

    private array $issues = [];

    private array $plan = [];

    /** Видените номера по таблици (за повторенията). */
    private array $seen = [];

    /** Периодите на имотите по договори: вид → имот → [[от, до, договор, ред]]. */
    private array $periods = ['owner' => [], 'lease' => []];

    /** Собственикът по договорите за управление, за проверката на tblИмоти. */
    private array $contractOwners = [];

    /**
     * @param  array{tables: array, skipped: list<string>, problems: list<array>}  $read
     * @return array{issues: list<array>, counts: array<string, int>, plan: array, files: list<string>, skipped: list<string>, has_errors: bool}
     */
    public function build(array $read, int $companyId): array
    {
        $this->companyId = $companyId;
        $this->today = CarbonImmutable::today()->toDateString();
        $this->tables = $read['tables'];
        foreach ($read['problems'] as $problem) {
            $this->issues[] = ['level' => 'error', 'file' => $problem['file'], 'row' => null, 'column' => null, 'message' => $problem['message']];
        }

        $this->checkFiles();
        $this->plan = ['property_types' => [], 'brokers' => [], 'properties' => [], 'owners' => [], 'tenants' => [], 'beneficiaries' => [],
            'owner_beneficiaries' => [], 'owner_contracts' => [], 'lease_contracts' => [], 'providers' => [], 'utility_accounts' => [], 'funds' => []];

        $this->brokers();
        $this->properties();
        $this->parties('owners', 'ID_Собственик', 'Име');
        $this->parties('tenants', 'ID_Наемател', 'Име_Наемател');
        $this->beneficiaries();
        $this->ownerContracts();
        $this->leaseContracts();
        $this->overlaps();
        $this->propertyChecks();
        $this->payees();
        $this->utilities();

        return [
            'issues' => $this->issues,
            'counts' => $this->counts(),
            'plan' => $this->plan,
            'files' => array_values(array_map(fn ($t) => $t['file'], $this->tables)),
            'skipped' => $read['skipped'],
            'has_errors' => collect($this->issues)->contains('level', 'error'),
        ];
    }

    // ------------------------------------------------------------------ файлове

    private function checkFiles(): void
    {
        foreach (AccessTables::TABLES as $key => [$label, , , $columns]) {
            if (! isset($this->tables[$key])) {
                $this->issues[] = ['level' => 'error', 'file' => $label, 'row' => null, 'column' => null, 'message' => __('access.errors.missing_file', ['file' => $label])];

                continue;
            }
            $missing = array_diff($columns, $this->tables[$key]['headers']);
            foreach ($missing as $column) {
                $this->error($key, null, $column, 'missing_column', ['column' => $column]);
            }
            if ($missing !== []) {
                $this->tables[$key]['rows'] = []; // без всички колони таблицата не се чете
            }
        }
    }

    // ------------------------------------------------------------------ регистър

    private function brokers(): void
    {
        $nameColumn = $this->column('brokers', fn ($h) => str_starts_with(mb_strtolower($h), 'име'));
        foreach ($this->rows('brokers') as $row) {
            $id = $this->id('brokers', $row, 'ID_Брокер');
            if ($id === null || ! $this->unique('brokers', $row, 'ID_Брокер', $id, 'brokers')) {
                continue;
            }
            $name = $this->text('brokers', $row, $nameColumn, 255, true);
            $this->plan['brokers'][$id] = ['number' => $id, 'name' => $name, 'phone' => $this->text('brokers', $row, 'Телефон', 50),
                'email' => $this->text('brokers', $row, 'Email', 255)];
        }
    }

    private function properties(): void
    {
        $reserved = DB::table('reserved_property_numbers')->where('company_id', $this->companyId)->pluck('number')->map(fn ($n) => (int) $n)->flip();
        foreach ($this->rows('properties') as $row) {
            $id = $this->id('properties', $row, 'ID_Имот');
            if ($id === null || ! $this->unique('properties', $row, 'ID_Имот', $id, 'properties')) {
                continue;
            }
            if ($reserved->has($id)) {
                $this->error('properties', $row, 'ID_Имот', 'taken', ['number' => $id]);
            }
            $code = $this->id('properties', $row, 'Тип_Имот');
            if ($code !== null && ! isset(self::PROPERTY_TYPES[$code])) {
                $this->error('properties', $row, 'Тип_Имот', 'unknown_code', ['column' => 'Тип_Имот']);
            }
            $broker = $this->id('properties', $row, 'ID_Брокер', false);
            if ($broker !== null && ! isset($this->plan['brokers'][$broker])) {
                $this->error('properties', $row, 'ID_Брокер', 'not_found', ['number' => $broker, 'file' => 'tblБрокери']);
            }
            $active = $this->bool('properties', $row, 'Активен');
            $street = trim((string) preg_replace('/^\s*(гр\.\s*)?София\s*,?\s*/iu', '', $row['Адрес']));
            $note = $this->text('properties', $row, 'Бележка', null);
            $street = $this->address('properties', $row, 'Адрес', $street);

            $type = self::PROPERTY_TYPES[$code] ?? null;
            if ($type !== null && ! array_key_exists($type, $this->plan['property_types'])) {
                $this->plan['property_types'][$type] = DB::table('property_types')->where('company_id', $this->companyId)->where('name', $type)->value('id');
            }
            $this->plan['properties'][$id] = ['number' => $id, 'type' => $type, 'broker' => $broker, 'city' => 'София', 'street' => $street,
                'note' => $note, 'archived' => ! $active, 'row' => $row['_row'], 'owner' => $this->id('properties', $row, 'ID_Собственик', false)];
        }
    }

    /** Собственици или наематели. */
    private function parties(string $key, string $idColumn, string $nameColumn): void
    {
        foreach ($this->rows($key) as $row) {
            $id = $this->id($key, $row, $idColumn);
            if ($id === null || ! $this->unique($key, $row, $idColumn, $id, $key)) {
                continue;
            }
            $party = ['number' => $id, 'name' => $this->text($key, $row, $nameColumn, 255, true)];
            if ($key === 'tenants') {
                // ЕГН не се внася: от ЕГН_ЕИК се взима само ЕИК (9 или 13 цифри); всичко друго е предупреждение (01.12.2026).
                $code = preg_replace('/\s+/', '', (string) preg_replace('/^BG/i', '', trim($row['ЕГН_ЕИК'])));
                $party += ['kind' => 'individual', 'eik' => null];
                if ($code !== '' && ctype_digit($code) && in_array(strlen($code), [9, 13], true)) {
                    $party = ['kind' => 'legal', 'eik' => $code] + $party;
                } elseif ($code !== '') {
                    $this->warning($key, $row, 'ЕГН_ЕИК', 'eik');
                }
            }
            $note = $this->text($key, $row, 'Бележка', null);

            $this->plan[$key][$id] = $party + [
                'phone' => $this->text($key, $row, 'Телефон', 50), 'email' => $this->text($key, $row, 'Email', 255), 'note' => $note];
        }
    }

    private function beneficiaries(): void
    {
        foreach ($this->rows('beneficiaries') as $row) {
            $id = $this->id('beneficiaries', $row, 'ID_Бенефициент');
            if ($id === null || ! $this->unique('beneficiaries', $row, 'ID_Бенефициент', $id, 'beneficiaries')) {
                continue;
            }
            $iban = Iban::normalize($row['IBAN']);
            $encrypted = null;
            if ($iban !== '') {
                if (Iban::isValid($iban)) {
                    $encrypted = Crypt::encryptString($iban); // и в прегледа (в сесията) IBAN е шифрован
                } else {
                    $this->warning('beneficiaries', $row, 'IBAN', 'iban');
                }
            }
            $this->plan['beneficiaries'][$id] = ['number' => $id, 'name' => $this->text('beneficiaries', $row, 'Име_Бенефициент', 255, true),
                'iban' => $encrypted, 'owner' => null];
        }
    }

    // ------------------------------------------------------------------ договори

    private function ownerContracts(): void
    {
        $lines = $this->detailRows('owner_lines', 'ID_ДУ_Детайли', 'ID_ДУ', 'owner_contracts', 'tblДУ');
        foreach ($this->rows('owner_contracts') as $row) {
            $id = $this->id('owner_contracts', $row, 'ID_ДУ');
            if ($id === null || ! $this->unique('owner_contracts', $row, 'ID_ДУ', $id, 'owner_contracts')) {
                continue;
            }
            $signed = $this->date('owner_contracts', $row, 'Дата_ДУ', true);
            $term = $this->date('owner_contracts', $row, 'Дата_Прекратяване_ДУ');
            $code = $this->id('owner_contracts', $row, 'ID_Тип_ДУ');
            $type = $code === null ? null : (self::OWNER_TYPES[$code] ?? null);
            if ($code !== null && $type === null) {
                $this->error('owner_contracts', $row, 'ID_Тип_ДУ', 'unknown_code', ['column' => 'ID_Тип_ДУ']);
            }
            $owner = $this->id('owner_contracts', $row, 'ID_Собственик', false);
            if ($owner !== null && ! isset($this->plan['owners'][$owner])) {
                $this->error('owner_contracts', $row, 'ID_Собственик', 'not_found', ['number' => $owner, 'file' => 'tblСобственици']);
                $owner = null;
            } elseif ($owner === null && $type !== null && $type !== OwnerContractType::Own) {
                $this->error('owner_contracts', $row, 'ID_Собственик', 'owner_required');
            }

            $method = null;
            $beneficiary = null;
            if ($type !== null && $type !== OwnerContractType::Own) {
                $methodCode = $this->id('owner_contracts', $row, 'ID_Тип_Плащане', false);
                $method = $methodCode === null ? null : (self::PAYMENT_METHODS[$methodCode] ?? null);
                if ($methodCode === null) {
                    $this->error('owner_contracts', $row, 'ID_Тип_Плащане', 'payment_required');
                } elseif ($method === null) {
                    $this->error('owner_contracts', $row, 'ID_Тип_Плащане', 'unknown_code', ['column' => 'ID_Тип_Плащане']);
                }
                $beneficiary = $this->id('owner_contracts', $row, 'ID_Бенефициент', false);
                if ($beneficiary !== null && ! isset($this->plan['beneficiaries'][$beneficiary])) {
                    $this->error('owner_contracts', $row, 'ID_Бенефициент', 'not_found', ['number' => $beneficiary, 'file' => 'tblБенефициенти']);
                    $beneficiary = null;
                }
            }

            $rows = $lines[$id] ?? [];
            if ($rows === []) {
                $this->error('owner_contracts', $row, 'ID_ДУ', 'no_lines');

                continue;
            }
            if ($type === null) {
                continue;
            }
            $calculation = $type->calculation()->value;
            foreach ($rows as &$line) {
                $line['value'] = null;
                $line['commission'] = null;
                if ($calculation === 'fixed') {
                    $line['value'] = $this->money('owner_lines', $line['source'], 'Фиксиран_Наем');
                    if ($line['value'] === null) {
                        $this->error('owner_lines', $line['source'], 'Фиксиран_Наем', 'fixed_amount');
                    }
                } elseif ($calculation === 'percent') {
                    $line['commission'] = $this->percent($line['source']);
                }
            }
            unset($line);
            if (collect($rows)->every(fn ($l) => $this->bool('owner_lines', $l['source'], 'Активен', false) === false) && $term === null) {
                $this->error('owner_contracts', $row, 'Дата_Прекратяване_ДУ', 'inactive_without_termination');
            }

            $built = $this->versions('owner_lines', $rows, $term, 'owner', $id);
            $commissions = $calculation === 'percent' ? $this->commissions($rows, $built['raw'], $row) : [];
            $start = $built['start'];
            if ($term !== null && $start !== null && $term <= $start) {
                $this->error('owner_contracts', $row, 'Дата_Прекратяване_ДУ', 'termination_before_start');
            }
            if ($owner !== null) {
                $this->contractOwners[$id] = $owner;
            }

            $this->plan['owner_contracts'][$id] = ['number' => $id, 'type' => $type->value, 'calculation' => $calculation, 'owner' => $owner,
                'signed_on' => $signed, 'end_on' => $built['end_on'], 'terminated_on' => $term, 'start' => $start,
                'annexes' => $this->annexDates($built['lines'], array_slice($commissions, 1)), 'lines' => $built['lines'],
                'commissions' => $commissions, 'method' => $method?->value, 'beneficiary' => $beneficiary, 'row' => $row['_row']];
        }
    }

    private function leaseContracts(): void
    {
        $lines = $this->detailRows('lease_lines', 'ID_ДН_Детайли', 'ID_ДН', 'lease_contracts', 'tblДН');
        foreach ($this->rows('lease_contracts') as $row) {
            $id = $this->id('lease_contracts', $row, 'ID_ДН');
            if ($id === null || ! $this->unique('lease_contracts', $row, 'ID_ДН', $id, 'lease_contracts')) {
                continue;
            }
            $signed = $this->date('lease_contracts', $row, 'Дата_ДН', true);
            $term = $this->date('lease_contracts', $row, 'Дата_Прекратяване_ДН');
            $tenant = $this->id('lease_contracts', $row, 'ID_Наемател');
            if ($tenant !== null && ! isset($this->plan['tenants'][$tenant])) {
                $this->error('lease_contracts', $row, 'ID_Наемател', 'not_found', ['number' => $tenant, 'file' => 'tblНаематели']);
            }
            $active = $this->bool('lease_contracts', $row, 'ДН_Активен');
            if (! $active && $term === null) {
                $this->error('lease_contracts', $row, 'Дата_Прекратяване_ДН', 'inactive_without_termination');
            } elseif ($term !== null && ($active === ($term <= $this->today))) {
                $this->warning('lease_contracts', $row, 'ДН_Активен', 'active_differs');
            }

            $rows = $lines[$id] ?? [];
            if ($rows === []) {
                $this->error('lease_contracts', $row, 'ID_ДН', 'no_lines');

                continue;
            }
            foreach ($rows as &$line) {
                $line['commission'] = null;
                $line['value'] = $this->money('lease_lines', $line['source'], 'Наем_Сума');
                if ($line['value'] === null) {
                    $this->error('lease_lines', $line['source'], 'Наем_Сума', 'required');
                }
            }
            unset($line);

            $built = $this->versions('lease_lines', $rows, $term, 'lease', $id);
            if ($term !== null && $built['start'] !== null && $term <= $built['start']) {
                $this->error('lease_contracts', $row, 'Дата_Прекратяване_ДН', 'termination_before_start');
            }
            $this->plan['lease_contracts'][$id] = ['number' => $id, 'tenant' => $tenant, 'signed_on' => $signed, 'end_on' => $built['end_on'],
                'terminated_on' => $term, 'annexes' => $this->annexDates($built['lines'], []), 'lines' => $built['lines']];
        }
    }

    /**
     * Редовете от детайлите по договор, с проверка на номера, договора и имота.
     *
     * @return array<int, list<array{source: array, property: int, from: string, end: ?string, term: ?string}>>
     */
    private function detailRows(string $key, string $idColumn, string $contractColumn, string $contractKey, string $contractFile): array
    {
        $contracts = collect($this->rows($contractKey))->map(fn ($r) => $this->intValue($r[$contractColumn]))->filter()->flip();
        $seen = [];
        $result = [];
        foreach ($this->rows($key) as $row) {
            $id = $this->id($key, $row, $idColumn);
            if ($id !== null && isset($seen[$id])) {
                $this->error($key, $row, $idColumn, 'duplicate', ['number' => $id]);
            }
            $seen[$id] = true;
            $contract = $this->id($key, $row, $contractColumn);
            if ($contract !== null && ! $contracts->has($contract)) {
                $this->error($key, $row, $contractColumn, 'not_found', ['number' => $contract, 'file' => $contractFile]);
                $contract = null;
            }
            $property = $this->id($key, $row, 'ID_Имот');
            if ($property !== null && ! isset($this->plan['properties'][$property])) {
                $this->error($key, $row, 'ID_Имот', 'not_found', ['number' => $property, 'file' => 'tblИмоти']);
                $property = null;
            }
            $from = $this->date($key, $row, 'Дата_Начало', true);
            $end = $this->date($key, $row, 'Дата_Край');
            $term = $this->date($key, $row, 'Дата_Прекратяване');
            if ($contract !== null && $property !== null && $from !== null) {
                $result[$contract][] = ['source' => $row, 'property' => $property, 'from' => $from, 'end' => $end, 'term' => $term];
            }
        }

        return $result;
    }

    /**
     * Редовете за един договор → редове с история и анекси.
     *
     * @return array{lines: list<array>, raw: list<array>, start: ?string, end_on: ?string}
     */
    private function versions(string $key, array $rows, ?string $contractTerm, string $kind, int $contract): array
    {
        $lines = [];
        $raw = [];
        foreach (collect($rows)->groupBy('property') as $property => $group) {
            $group = $group->sortBy([['from', 'asc'], [fn ($a, $b) => $a['source']['_row'] <=> $b['source']['_row']]])->values()->all();
            $segments = [];
            foreach ($group as $i => $row) {
                $term = $row['term'];
                if ($term !== null && $term <= $row['from']) {
                    $this->error($key, $row['source'], 'Дата_Прекратяване', 'termination_before_start');
                    $term = null;
                }
                $next = $group[$i + 1] ?? null;
                if ($next !== null) {
                    if ($next['from'] === $row['from'] || ($term !== null && $next['from'] < $term)) {
                        $this->error($key, $next['source'], 'Дата_Начало', 'rows_overlap', ['number' => $property]);
                    }
                    $to = $term ?? $next['from'];
                } else {
                    $to = $term !== null && $contractTerm !== null && $term >= $contractTerm ? null : $term;
                }
                $raw[] = ['from' => $row['from'], 'to' => $to, 'commission' => $row['commission'], 'source' => $row['source']];
                $segment = ['from' => $row['from'], 'to' => $to, 'value' => $row['value'], 'row' => $row['source']['_row']];
                $last = $segments === [] ? null : $segments[count($segments) - 1];
                if ($last !== null && $last['to'] === $segment['from'] && $last['value'] === $segment['value']) {
                    $segments[count($segments) - 1]['to'] = $segment['to']; // без промяна: продължава същият ред
                } else {
                    $segments[] = $segment;
                }
            }

            foreach ($segments as $i => $segment) {
                $previous = $segments[$i - 1] ?? null;
                $line = ['property' => (int) $property, 'from' => $segment['from'], 'to' => $segment['to'], 'value' => $segment['value'],
                    'annex' => null, 'closed' => null, 'row' => $segment['row']];
                if ($previous !== null) {
                    $line['annex'] = $segment['from']; // промяна или пак добавен
                    if ($previous['to'] !== $segment['from']) {
                        $lines[count($lines) - 1]['closed'] = $previous['to']; // махнат, после пак добавен
                    }
                }
                $lines[] = $line;
            }
            if ($segments !== [] && $segments[count($segments) - 1]['to'] !== null) {
                $lines[count($lines) - 1]['closed'] = $segments[count($segments) - 1]['to']; // махнат
            }
            foreach ($segments as $segment) {
                $to = $segment['to'] ?? $contractTerm;
                if ($contractTerm !== null && $to !== null && $to > $contractTerm) {
                    $to = $contractTerm;
                }
                $this->periods[$kind][(int) $property][] = ['from' => $segment['from'], 'to' => $to, 'contract' => $contract, 'row' => $segment['row'], 'key' => $key];
            }
        }
        $ends = array_filter(array_column($rows, 'end'));

        return ['lines' => $lines, 'raw' => $raw, 'start' => $rows === [] ? null : min(array_column($rows, 'from')),
            'end_on' => $ends === [] ? null : max($ends)];
    }

    /**
     * Комисионата на договора с история: към всяка дата еднаква за всички имоти.
     *
     * @return list<array{percent: string, from: string, to: ?string}>
     */
    private function commissions(array $rows, array $raw, array $header): array
    {
        if (collect($raw)->contains(fn ($r) => $r['commission'] === null)) {
            return []; // грешката е при реда
        }
        $bounds = collect($raw)->flatMap(fn ($r) => array_filter([$r['from'], $r['to']]))->unique()->sort()->values();
        $versions = [];
        $current = null;
        foreach ($bounds as $date) {
            $active = collect($raw)->filter(fn ($r) => $r['from'] <= $date && ($r['to'] === null || $r['to'] > $date));
            if ($active->isEmpty()) {
                continue;
            }
            $values = $active->pluck('commission')->unique()->values();
            if ($values->count() > 1) {
                $this->error('owner_contracts', $header, 'ID_ДУ', 'commission_differs', ['date' => CarbonImmutable::parse($date)->format('d.m.Y')]);

                return [];
            }
            if ($values[0] !== $current) {
                $versions[] = ['percent' => $values[0], 'from' => $date, 'to' => null];
                $current = $values[0];
            }
        }
        foreach ($versions as $i => $version) {
            $versions[$i]['to'] = $versions[$i + 1]['from'] ?? null;
        }

        return $versions;
    }

    /** Датите на анексите: промени, махнати и добавени имоти, смяна на комисионата. */
    private function annexDates(array $lines, array $laterCommissions): array
    {
        $dates = array_merge(array_filter(array_column($lines, 'annex')), array_filter(array_column($lines, 'closed')), array_column($laterCommissions, 'from'));
        $dates = array_values(array_unique($dates));
        sort($dates);

        return $dates;
    }

    /**
     * Комисионата на ред: процент (0,15 се чете като 15 %), повече от 0 и под 100.
     * Закръгля се до 2 знака преди проверката: Access пази 8 % като 0.0799999982 (02.12.2026).
     */
    private function percent(array $row): ?string
    {
        $value = $this->number($row['Комисиона']);
        if ($value !== null && $value > 0 && $value < 1) {
            $value *= 100;
        }
        $value = $value === null ? null : round($value, 2);
        if ($value === null || $value <= 0 || $value >= 100) {
            $this->error('owner_lines', $row, 'Комисиона', 'commission');

            return null;
        }

        return number_format(round($value, 2), 2, '.', '');
    }

    // ------------------------------------------------------------------ проверки между таблиците

    /** Един имот в два договора от един вид за един и същи период. */
    private function overlaps(): void
    {
        foreach ($this->periods as $kind => $properties) {
            foreach ($properties as $property => $periods) {
                usort($periods, fn ($a, $b) => [$a['from'], $a['row']] <=> [$b['from'], $b['row']]);
                foreach ($periods as $i => $period) {
                    foreach (array_slice($periods, 0, $i) as $earlier) {
                        if ($earlier['contract'] !== $period['contract'] && ($earlier['to'] === null || $earlier['to'] > $period['from'])) {
                            $this->error($period['key'], ['_row' => $period['row']], 'ID_Имот', 'overlap', ['number' => $property]);

                            break;
                        }
                    }
                }
            }
        }
    }

    private function covers(array $periods, string $day): ?array
    {
        foreach ($periods as $period) {
            if ($period['from'] <= $day && ($period['to'] === null || $period['to'] > $day)) {
                return $period;
            }
        }

        return null;
    }

    /** Неактивен имот в действащ договор; собственикът в tblИмоти; наем без договор за управление. */
    private function propertyChecks(): void
    {
        foreach ($this->plan['properties'] as $id => $property) {
            $row = ['_row' => $property['row']];
            $owner = $this->covers($this->periods['owner'][$id] ?? [], $this->today);
            if ($property['archived'] && ($owner !== null || $this->covers($this->periods['lease'][$id] ?? [], $this->today) !== null)) {
                $this->error('properties', $row, 'Активен', 'archived_in_use', ['number' => $id]);
            }
            $contractOwner = $owner === null ? null : ($this->contractOwners[$owner['contract']] ?? null);
            if ($property['owner'] !== null && $contractOwner !== null && $property['owner'] !== $contractOwner) {
                $this->warning('properties', $row, 'ID_Собственик', 'property_owner', ['number' => $id]);
            }
        }
        foreach ($this->periods['lease'] as $property => $periods) {
            foreach ($periods as $period) {
                if ($this->covers($this->periods['owner'][$property] ?? [], $period['from']) === null) {
                    $this->warning('lease_lines', ['_row' => $period['row']], 'ID_Имот', 'without_management', ['number' => $property]);
                }
            }
        }
    }

    /**
     * Получателят по договорите: бенефициент със същото име като собственика по
     * негов договор се свързва с него; без бенефициент — „самият собственик“.
     */
    private function payees(): void
    {
        $same = fn (string $a, string $b) => mb_strtolower(preg_replace('/\s+/u', ' ', trim($a))) === mb_strtolower(preg_replace('/\s+/u', ' ', trim($b)));
        $linked = [];
        foreach ($this->plan['owner_contracts'] as $contract) {
            [$owner, $beneficiary] = [$contract['owner'], $contract['beneficiary']];
            if ($owner === null || $beneficiary === null || $this->plan['beneficiaries'][$beneficiary]['owner'] !== null) {
                continue;
            }
            if ($same((string) $this->plan['beneficiaries'][$beneficiary]['name'], (string) $this->plan['owners'][$owner]['name'])) {
                if (isset($linked[$owner])) {
                    if ($linked[$owner] !== $beneficiary) {
                        $this->warning('owner_contracts', ['_row' => $contract['row']], 'ID_Бенефициент', 'beneficiary_link');
                    }

                    continue;
                }
                $this->plan['beneficiaries'][$beneficiary]['owner'] = $owner;
                $linked[$owner] = $beneficiary;
            }
        }
        foreach ($this->plan['owner_contracts'] as $id => $contract) {
            if ($contract['calculation'] === 'own' || $contract['owner'] === null) {
                continue;
            }
            if ($contract['beneficiary'] === null) {
                if (isset($linked[$contract['owner']])) {
                    $this->plan['owner_contracts'][$id]['beneficiary'] = $linked[$contract['owner']];
                } else {
                    $this->plan['owner_beneficiaries'][$contract['owner']] = $this->plan['owners'][$contract['owner']]['name'];
                }
            }
            $beneficiary = $this->plan['owner_contracts'][$id]['beneficiary'];
            if ($contract['method'] === PaymentMethod::Bank->value && ($beneficiary === null || $this->plan['beneficiaries'][$beneficiary]['iban'] === null)) {
                $this->warning('owner_contracts', ['_row' => $contract['row']], 'ID_Тип_Плащане', 'bank_without_iban');
            }
        }
    }

    // ------------------------------------------------------------------ битови

    private function utilities(): void
    {
        $nameColumn = $this->column('providers', fn ($h) => $h !== 'ID_Доставчик_Битови' && (str_starts_with(mb_strtolower($h), 'име') || str_contains(mb_strtolower($h), 'доставчик')));
        foreach ($this->rows('providers') as $row) {
            $id = $this->id('providers', $row, 'ID_Доставчик_Битови');
            if ($id === null || isset($this->plan['providers'][$id])) {
                $id !== null && $this->error('providers', $row, 'ID_Доставчик_Битови', 'duplicate', ['number' => $id]);

                continue;
            }
            $name = $this->text('providers', $row, $nameColumn, 255, true);
            $taken = $name !== null && (collect($this->plan['providers'])->contains('name', $name) || DB::table('providers')->where('company_id', $this->companyId)
                ->where(fn ($q) => $q->where('name', $name)->orWhere('epay_name', $name))->exists());
            if ($taken) {
                $this->error('providers', $row, $nameColumn, 'name_taken', ['name' => $name]);
            }
            $this->plan['providers'][$id] = ['name' => $name, 'kinds' => []];
        }

        $typeColumn = $this->column('utility_types', fn ($h) => $h !== 'ID_Тип_Начисление');
        $types = [];
        foreach ($this->rows('utility_types') as $row) {
            $id = $this->id('utility_types', $row, 'ID_Тип_Начисление');
            if ($id !== null && $typeColumn !== null) {
                $types[$id] = trim($row[$typeColumn]);
            }
        }

        $keys = [];
        $fundRows = [];
        foreach ($this->rows('utility_accounts') as $row) {
            $id = $this->id('utility_accounts', $row, 'ID_АН');
            $property = $this->id('utility_accounts', $row, 'ID_Имот');
            if ($property !== null && ! isset($this->plan['properties'][$property])) {
                $this->error('utility_accounts', $row, 'ID_Имот', 'not_found', ['number' => $property, 'file' => 'tblИмоти']);
                $property = null;
            }
            $provider = $this->id('utility_accounts', $row, 'ID_Доставчик_Битови', false);
            if ($provider !== null && ! isset($this->plan['providers'][$provider])) {
                $this->error('utility_accounts', $row, 'ID_Доставчик_Битови', 'not_found', ['number' => $provider, 'file' => 'tblДоставчици_Битови']);
                $provider = null;
            }

            $type = trim($row['ID_Тип_Битови']);
            if ($this->intValue($type) !== null) {
                $type = $types[$this->intValue($type)] ?? null;
                $type ?? $this->error('utility_accounts', $row, 'ID_Тип_Битови', 'not_found', ['number' => trim($row['ID_Тип_Битови']), 'file' => 'tblТип_Начисление']);
            }
            $kind = null;
            if ($type !== null && $type !== '') {
                $kind = $this->utilityKind($type);
                if ($kind === false) {
                    $this->error('utility_accounts', $row, 'ID_Тип_Битови', 'utility_kind', ['name' => $type]);
                    $kind = null;
                } elseif ($kind === null) {
                    $this->error('utility_accounts', $row, 'ID_Тип_Битови', 'unknown_code', ['column' => 'ID_Тип_Битови']);
                }
            } elseif ($type === '') {
                $this->error('utility_accounts', $row, 'ID_Тип_Битови', 'required');
            }

            $billing = match (mb_strtolower(trim($row['Тип_Отчитане']))) {
                'реално' => 'actual', 'фиксирано' => 'fixed', default => null,
            };
            $billing ?? $this->error('utility_accounts', $row, 'Тип_Отчитане', 'unknown_code', ['column' => 'Тип_Отчитане']);
            $amount = null;
            if ($billing === 'fixed') {
                $amount = $this->money('utility_accounts', $row, 'Фиксирана_Сума');
                if ($amount === null || (float) $amount <= 0) {
                    $this->error('utility_accounts', $row, 'Фиксирана_Сума', 'fixed_utility_amount');
                }
            }
            $number = $this->text('utility_accounts', $row, 'АН_Битови', 50);
            if ($billing === 'actual' && $number === null) {
                $this->error('utility_accounts', $row, 'АН_Битови', 'required');
            }
            if ($billing === 'actual' && $provider === null && trim($row['ID_Доставчик_Битови']) === '') {
                $this->error('utility_accounts', $row, 'ID_Доставчик_Битови', 'required');
            }
            if ($number !== null) {
                $key = $provider.'|'.\App\Models\UtilityAccount::numberKey($number);
                if (isset($keys[$key])) {
                    $this->error('utility_accounts', $row, 'АН_Битови', 'utility_duplicate');
                }
                $keys[$key] = true;
            }
            $fund = $this->id('utility_accounts', $row, 'Фонд', false);
            if ($fund === null && trim($row['Фонд']) === '' && $billing === 'fixed') {
                $this->warning('utility_accounts', $row, 'Фонд', 'fund_missing');
            }
            $archived = $property !== null && $this->plan['properties'][$property]['archived'];
            if ($archived) {
                $this->warning('utility_accounts', $row, 'ID_Имот', 'archived_utility');
            }
            if ($provider !== null && $kind !== null) {
                $this->plan['providers'][$provider]['kinds'][$kind] = true;
            }
            $this->plan['utility_accounts'][] = ['id' => $id, 'property' => $property, 'provider' => $provider, 'number' => $number, 'kind' => $kind,
                'billing' => $billing, 'fixed_amount' => $amount, 'archived' => $archived, 'fund' => $fund];
            $fundRows[] = ['row' => $row, 'fund' => $fund, 'fixed' => $billing === 'fixed', 'property' => $property, 'archived' => $archived,
                'index' => count($this->plan['utility_accounts']) - 1];
        }
        $this->funds($fundRows);
    }

    /**
     * Фондовете (29.11.2026): колоната „Фонд“ е номерът на фонда (аналитиката
     * 406/N). Абонатите с еднакъв номер са в един фонд с всичките им имоти;
     * фондът получава този номер и име „Фонд N“. Фиксиран абонат без номер —
     * отделен фонд със следващия свободен номер (жълто). Реален абонат с номер
     * „се плаща от фонда“.
     */
    private function funds(array $rows): void
    {
        $taken = DB::table('funds')->where('company_id', $this->companyId)->pluck('number')->map(fn ($n) => (int) $n)->flip()->all();
        $reported = [];
        foreach ($rows as $row) {
            $number = $row['fund'];
            if ($number === null) {
                continue;
            }
            if (isset($taken[$number])) {
                if (! isset($reported[$number])) {
                    $this->error('utility_accounts', $row['row'], 'Фонд', 'taken', ['number' => $number]);
                    $reported[$number] = true;
                }

                continue;
            }
            $this->addToFund($number, $row);
        }
        $next = max([0, ...array_keys($taken), ...array_keys($this->plan['funds'])]);
        foreach ($rows as $row) {
            if ($row['fund'] === null && $row['fixed'] && trim($row['row']['Фонд']) === '') {
                $this->plan['utility_accounts'][$row['index']]['fund'] = ++$next;
                $this->addToFund($next, $row);
            }
        }
        ksort($this->plan['funds']);
    }

    private function addToFund(int $number, array $row): void
    {
        $fund = $this->plan['funds'][$number] ?? ['number' => $number, 'name' => __('access.fund_name', ['number' => $number]), 'properties' => [], 'archived' => true];
        if ($row['property'] !== null && ! in_array($row['property'], $fund['properties'], true)) {
            $fund['properties'][] = $row['property'];
        }
        $fund['archived'] = $fund['archived'] && $row['archived']; // архивиран само ако всичките му абонати са архивирани
        $this->plan['funds'][$number] = $fund;
    }

    /** Видът на битовата услуга по името; false = не е битова услуга (неустойка, депозит, наем); null = непознат. */
    private function utilityKind(string $name): string|false|null
    {
        $name = mb_strtolower(trim($name));
        $starts = fn (string ...$prefixes) => collect($prefixes)->contains(fn ($p) => str_starts_with($name, $p));

        return match (true) {
            $starts('неустойк', 'депозит', 'наем') => false,
            $starts('електро', 'ток') => 'electricity',
            $starts('вода', 'вик', 'в и к') => 'water',
            $starts('топло', 'парно') => 'heating',
            $starts('газ') => 'gas',
            $starts('интернет') => 'internet',
            $name === 'он' || $starts('он ', 'он(', 'общи') => 'common',
            $starts('друг') => 'other',
            default => null,
        };
    }

    // ------------------------------------------------------------------ броят

    private function counts(): array
    {
        $ownerAnnexes = array_sum(array_map(fn ($c) => count($c['annexes']), $this->plan['owner_contracts']));
        $leaseAnnexes = array_sum(array_map(fn ($c) => count($c['annexes']), $this->plan['lease_contracts']));

        return [
            'property_types' => count(array_filter($this->plan['property_types'], fn ($id) => $id === null)),
            'brokers' => count($this->plan['brokers']),
            'properties' => count($this->plan['properties']),
            'archived' => count(array_filter($this->plan['properties'], fn ($p) => $p['archived'])),
            'owners' => count($this->plan['owners']),
            'tenants' => count($this->plan['tenants']),
            'beneficiaries' => count($this->plan['beneficiaries']) + count($this->plan['owner_beneficiaries']),
            'owner_contracts' => count($this->plan['owner_contracts']),
            'owner_annexes' => $ownerAnnexes,
            'lease_contracts' => count($this->plan['lease_contracts']),
            'lease_annexes' => $leaseAnnexes,
            'providers' => count($this->plan['providers']),
            'utility_accounts' => count($this->plan['utility_accounts']),
            'funds' => count($this->plan['funds']),
        ];
    }

    // ------------------------------------------------------------------ помощни

    private function rows(string $key): array
    {
        return $this->tables[$key]['rows'] ?? [];
    }

    private function file(string $key): string
    {
        return AccessTables::TABLES[$key][0];
    }

    /** Първата колона на таблицата, която отговаря на условието. */
    private function column(string $key, callable $test): ?string
    {
        foreach ($this->tables[$key]['headers'] ?? [] as $header) {
            if ($header !== '' && $test($header)) {
                return $header;
            }
        }

        return null;
    }

    private function error(string $key, ?array $row, ?string $column, string $message, array $replace = []): void
    {
        $this->issues[] = ['level' => 'error', 'file' => $this->file($key), 'row' => $row['_row'] ?? null, 'column' => $column,
            'message' => __('access.errors.'.$message, $replace)];
    }

    private function warning(string $key, ?array $row, ?string $column, string $message, array $replace = []): void
    {
        $this->issues[] = ['level' => 'warning', 'file' => $this->file($key), 'row' => $row['_row'] ?? null, 'column' => $column,
            'message' => __('access.warnings.'.$message, $replace)];
    }

    private function intValue(string $value): ?int
    {
        $value = trim($value);

        return preg_match('/^\d+(\.0+)?$/', $value) && (int) $value > 0 ? (int) $value : null;
    }

    /** Номер (ID): цяло число от 1. Празно — грешка, ако е задължително. */
    private function id(string $key, array $row, string $column, bool $required = true): ?int
    {
        $value = trim((string) ($row[$column] ?? ''));
        if ($value === '' || $value === '0') {
            $required && $this->error($key, $row, $column, 'required');

            return null;
        }
        $id = $this->intValue($value);
        $id ?? $this->error($key, $row, $column, 'number');

        return $id;
    }

    /** Номерът не се повтаря във файла и не е зает във фирмата. */
    private function unique(string $key, array $row, string $column, int $id, string $table): bool
    {
        if (isset($this->seen[$key][$id])) {
            $this->error($key, $row, $column, 'duplicate', ['number' => $id]);

            return false;
        }
        $this->seen[$key][$id] = true;
        if (DB::table($table)->where('company_id', $this->companyId)->where('number', $id)->exists()) {
            $this->error($key, $row, $column, 'taken', ['number' => $id]);
        }

        return true;
    }

    private function text(string $key, array $row, ?string $column, ?int $max, bool $required = false): ?string
    {
        $value = $column === null ? '' : trim((string) ($row[$column] ?? ''));
        if ($value === '') {
            $required && $this->error($key, $row, $column, 'required');

            return null;
        }
        if ($max !== null && mb_strlen($value) > $max) {
            $this->error($key, $row, $column, 'too_long', ['max' => $max]);

            return mb_substr($value, 0, $max);
        }

        return $value;
    }

    /** Адресът отива целият в „улица“ (до 255 знака); по-дълъг е грешка, никога не отива в бележката (29.11.2026). */
    private function address(string $key, array $row, string $column, string $text): ?string
    {
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) > 255) {
            $this->error($key, $row, $column, 'too_long', ['max' => 255]);

            return null;
        }

        return $text;
    }

    /** Да/не от Access (1, -1, true, да; 0, false, не). Непознато — предупреждение и $default. */
    private function bool(string $key, array $row, string $column, bool $default = true): bool
    {
        $value = mb_strtolower(trim((string) ($row[$column] ?? '')));

        return match ($value) {
            '1', '-1', 'true', 'да', 'yes', 'истина' => true,
            '0', 'false', 'не', 'no', 'лъжа' => false,
            default => (function () use ($key, $row, $column, $default) {
                $default && $this->warning($key, $row, $column, 'active');

                return $default;
            })(),
        };
    }

    /** Дата като гггг-мм-дд: число на Excel или текст дд.мм.гггг (може и с час). */
    private function date(string $key, array $row, string $column, bool $required = false): ?string
    {
        $value = trim((string) ($row[$column] ?? ''));
        if ($value === '') {
            $required && $this->error($key, $row, $column, 'required');

            return null;
        }
        if (preg_match('/^\d+(\.\d+)?$/', $value)) {
            $date = (float) $value > 0 ? XlsxReader::dateFromSerial((float) $value)->startOfDay() : null;
        } else {
            $date = BgDate::parse((string) preg_replace('/\s+\d{1,2}:\d{2}(:\d{2})?$/', '', $value));
        }
        if ($date === null) {
            $this->error($key, $row, $column, 'date');

            return null;
        }

        return $date->toDateString();
    }

    private function number(string $value): ?float
    {
        $text = str_replace([' ', "\u{00A0}", '%'], '', trim($value));
        if ($text === '') {
            return null;
        }
        $text = str_contains($text, ',') && ! str_contains($text, '.') ? str_replace(',', '.', $text) : str_replace(',', '', $text);

        // И научен запис (7.9999998211860657E-2): така Excel пише числата от Access (02.12.2026).
        return preg_match('/^-?\d+(\.\d+)?([eE][-+]?\d+)?$/', $text) ? (float) $text : null;
    }

    /** Сума (0 или повече) като „123.45“, закръглена до стотинки преди проверката (549.9999847 → 550.00); празно = null; грешна — червено. */
    private function money(string $key, array $row, string $column): ?string
    {
        $value = trim((string) ($row[$column] ?? ''));
        if ($value === '') {
            return null;
        }
        $number = $this->number($value);
        $number = $number === null ? null : round($number, 2);
        if ($number === null || $number < 0) {
            $this->error($key, $row, $column, 'amount');

            return null;
        }

        return number_format(round($number, 2), 2, '.', '');
    }
}
