<?php

namespace App\Services\Access;

use App\Support\Xlsx\XlsxReader;
use Illuminate\Http\UploadedFile;

/**
 * Чете таблиците от Access, изведени като .xlsx (ред 1 са заглавията). Коя
 * таблица е кой файл се познава по заглавията, не по името на файла. Таблиците,
 * които не се внасят (tblДепозити, tblНеустойки, tblТип_ДУ, tblТип_Имот,
 * tblТип_Плащане), се познават по името и само се изброяват. Файловете не се
 * пазят: четат се от временното място на качването.
 */
final class AccessTables
{
    /**
     * Таблица → [име в Access, колони за разпознаване, колони, които не трябва
     * да има, всички нужни колони].
     */
    public const TABLES = [
        'brokers' => ['tblБрокери', ['ID_Брокер'], ['ID_Имот'], ['ID_Брокер']],
        'properties' => ['tblИмоти', ['ID_Имот', 'Адрес'], ['ID_ДУ', 'ID_ДН', 'ID_АН'], ['ID_Имот', 'Адрес', 'ID_Собственик', 'ID_Брокер', 'Тип_Имот', 'Бележка', 'Активен']],
        'owners' => ['tblСобственици', ['ID_Собственик', 'Име'], ['ID_Имот', 'ID_ДУ'], ['ID_Собственик', 'Име', 'ЕГН_ЕИК', 'Адрес_ЛК', 'Телефон', 'Email', 'Бележка']],
        'beneficiaries' => ['tblБенефициенти', ['ID_Бенефициент', 'Име_Бенефициент'], ['ID_ДУ'], ['ID_Бенефициент', 'Име_Бенефициент', 'IBAN']],
        'tenants' => ['tblНаематели', ['ID_Наемател', 'Име_Наемател'], ['ID_ДН'], ['ID_Наемател', 'Име_Наемател', 'ЕГН_ЕИК', 'Адрес_ЛК', 'Телефон', 'Email', 'Бележка']],
        'owner_contracts' => ['tblДУ', ['ID_ДУ', 'Дата_ДУ'], ['ID_ДУ_Детайли'], ['ID_ДУ', 'Дата_ДУ', 'Дата_Прекратяване_ДУ', 'ID_Собственик', 'ID_Тип_ДУ', 'ID_Тип_Плащане', 'ID_Бенефициент']],
        'owner_lines' => ['tblДУ_Детайли', ['ID_ДУ_Детайли'], [], ['ID_ДУ_Детайли', 'ID_ДУ', 'ID_Имот', 'Дата_Начало', 'Дата_Край', 'Дата_Прекратяване', 'Комисиона', 'Фиксиран_Наем', 'Активен']],
        'lease_contracts' => ['tblДН', ['ID_ДН', 'Дата_ДН'], ['ID_ДН_Детайли'], ['ID_ДН', 'Дата_ДН', 'Дата_Прекратяване_ДН', 'ID_Наемател', 'ДН_Активен']],
        'lease_lines' => ['tblДН_Детайли', ['ID_ДН_Детайли'], [], ['ID_ДН_Детайли', 'ID_ДН', 'ID_Имот', 'Дата_Начало', 'Дата_Край', 'Дата_Прекратяване', 'Наем_Сума']],
        'providers' => ['tblДоставчици_Битови', ['ID_Доставчик_Битови'], ['ID_АН'], ['ID_Доставчик_Битови']],
        // ID_Тип_Битови в tblАН_Битови сочи към tblТип_Начисление (номер → име; уточнено 29.11.2026).
        'utility_types' => ['tblТип_Начисление', ['ID_Тип_Начисление'], ['ID_АН'], ['ID_Тип_Начисление']],
        'utility_accounts' => ['tblАН_Битови', ['ID_АН'], [], ['ID_АН', 'ID_Имот', 'ID_Доставчик_Битови', 'ID_Тип_Битови', 'АН_Битови', 'Тип_Отчитане', 'Фиксирана_Сума', 'Фонд']],
    ];

    /** Таблиците, които не се внасят (по началото на името на файла). */
    public const SKIPPED = ['tblДепозити', 'tblНеустойки', 'tblТип_Битови', 'tblТип_ДУ', 'tblТип_Имот', 'tblТип_Плащане'];

    /** По-разпознаваемите първо: таблица с ID_Имот и ID_Брокер е имотите, не брокерите. */
    private const ORDER = ['owner_lines', 'lease_lines', 'utility_accounts', 'properties', 'owner_contracts', 'lease_contracts',
        'owners', 'tenants', 'beneficiaries', 'brokers', 'providers', 'utility_types'];

    /**
     * @param  list<UploadedFile>  $files
     * @return array{tables: array<string, array{file: string, headers: list<string>, rows: list<array>}>, skipped: list<string>, problems: list<array{file: string, message: string}>}
     */
    public function read(array $files): array
    {
        $tables = [];
        $skipped = [];
        $problems = [];

        foreach ($files as $file) {
            $name = (string) $file->getClientOriginalName();
            $base = pathinfo($name, PATHINFO_FILENAME);
            if ($this->isSkipped($base)) {
                $skipped[] = $base;

                continue;
            }

            $sheet = (new XlsxReader)->rows((string) $file->getRealPath());
            if ($sheet === null || $sheet === []) {
                $problems[] = ['file' => $name, 'message' => __('access.errors.not_xlsx', ['file' => $name])];

                continue;
            }

            $headers = array_map(fn ($h) => trim((string) $h), $this->dense($sheet[0]));
            $key = $this->detect($headers);
            if ($key === null) {
                $problems[] = ['file' => $name, 'message' => __('access.errors.unknown_file', ['file' => $name])];

                continue;
            }
            $label = self::TABLES[$key][0];
            // Известните колони с точното им име (без значение от главните букви).
            foreach ($headers as $index => $header) {
                foreach (self::TABLES[$key][3] as $known) {
                    if (mb_strtolower($header) === mb_strtolower($known)) {
                        $headers[$index] = $known;
                    }
                }
            }
            if (isset($tables[$key])) {
                $problems[] = ['file' => $name, 'message' => __('access.errors.twice', ['file' => $label])];

                continue;
            }

            $rows = [];
            foreach (array_slice($sheet, 1) as $i => $cells) {
                $row = [];
                foreach ($headers as $index => $header) {
                    if ($header !== '') {
                        $row[$header] = trim((string) ($cells[$index] ?? ''));
                    }
                }
                if (implode('', $row) === '') {
                    continue; // празен ред
                }
                $row['_row'] = $i + 2; // номерът на реда в Excel
                $rows[] = $row;
            }
            $tables[$key] = ['file' => $label, 'headers' => $headers, 'rows' => $rows];
        }

        return ['tables' => $tables, 'skipped' => $skipped, 'problems' => $problems];
    }

    private function isSkipped(string $base): bool
    {
        foreach (self::SKIPPED as $skipped) {
            if (mb_strtolower($base) === mb_strtolower($skipped) || str_starts_with(mb_strtolower($base), mb_strtolower($skipped).' ')) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> клетките на реда, с празните колони по средата */
    private function dense(array $cells): array
    {
        if ($cells === []) {
            return [];
        }
        $result = [];
        for ($i = 0; $i <= max(array_keys($cells)); $i++) {
            $result[] = (string) ($cells[$i] ?? '');
        }

        return $result;
    }

    private function detect(array $headers): ?string
    {
        $lower = array_map('mb_strtolower', $headers);
        foreach (self::ORDER as $key) {
            [, $required, $forbidden] = self::TABLES[$key];
            $hasAll = array_diff(array_map('mb_strtolower', $required), $lower) === [];
            $hasNone = array_intersect(array_map('mb_strtolower', $forbidden), $lower) === [];
            if ($hasAll && $hasNone) {
                return $key;
            }
        }

        return null;
    }
}
