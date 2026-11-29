<?php

namespace App\Services\Export;

use App\Models\ExportBatch;
use Carbon\CarbonImmutable;

/**
 * Сравняване на експортния файл от Access с пакета на програмата (PROJECT.md,
 * „План до истинската работа“, 28–29.11.2026). Само чете: нищо не се записва.
 *
 * Редовете се сдвояват на кръгове, всеки по-свободен от предишния (G — номерът
 * на документа — не се сравнява, двете програми номерират поотделно):
 * 1) еднакви сума (A), сметки (B), дата (C) и основание (J);
 * 2) различно основание; 3) различна дата (C, или I/O не са равни на C);
 * 4) различна сума; 5) различна сметка (едната страна, сумата, датата и
 * основанието са еднакви); останалото — само в единия файл. При няколко
 * възможни двойки — по реда във файла.
 *
 * Отрицателна сума с разменени сметки е същият ред (бележка „записано обратно“):
 * редът се обръща към положителна сума преди съпоставянето и в сборовете.
 * D–F, H, K–N: само по едно общо предупреждение за колона. Сборове по сметка
 * (без аналитиката) и по пълната сметка: дебит, кредит и разликата в
 * „дебит минус кредит“ (Access минус програмата).
 */
final class ExportComparison
{
    /** Колоните с постоянна стойност по шаблона: индекс => [буква, очаквано]. */
    private const FIXED = [3 => ['D', ''], 4 => ['E', ''], 5 => ['F', ''], 7 => ['H', 'МО'], 10 => ['K', ''], 11 => ['L', ''], 12 => ['M', '1'], 13 => ['N', '1']];

    /** Кръговете: вид на разликата => полетата, които трябва да съвпаднат. */
    private const ROUNDS = [
        'equal' => ['cents', 'debit', 'credit', 'date', 'basis'],
        'basis' => ['cents', 'debit', 'credit', 'date'],
        'date' => ['cents', 'debit', 'credit', 'basis'],
        'amount' => ['debit', 'credit', 'date', 'basis'],
        'accounts_debit' => ['debit', 'cents', 'date', 'basis'],
        'accounts_credit' => ['credit', 'cents', 'date', 'basis'],
    ];

    public function __construct(private readonly MicroinvestRows $rows) {}

    /**
     * @param  list<array<int, string>>|null  $accessRows  редовете на файла (XlsxReader); null — не е xlsx
     */
    public function compare(?array $accessRows, ExportBatch $batch): array
    {
        $result = ['error' => null, 'equal' => 0, 'reversed' => [], 'differences' => [], 'only_access' => [], 'only_program' => [],
            'totals' => [], 'warnings' => [], 'invalid' => []];
        if ($accessRows === null) {
            return ['error' => __('export.compare.errors.not_xlsx')] + $result;
        }
        if (! $this->isTemplate($accessRows[0] ?? [])) {
            return ['error' => __('export.compare.errors.template')] + $result;
        }

        [$access, $result['invalid'], $result['warnings']] = $this->readAccess($accessRows);
        $program = $this->readProgram($batch);

        $pairs = $this->pair($access, $program);
        foreach ($pairs['pairs'] as [$kind, $a, $p]) {
            if ($kind === 'equal') {
                $result['equal']++;
                if ($a['flipped'] !== $p['flipped']) {
                    $result['reversed'][] = ['access' => $this->show($a), 'program' => $this->show($p)];
                }

                continue;
            }
            $result['differences'][] = ['kind' => str_starts_with($kind, 'accounts') ? 'accounts' : $kind, 'access' => $this->show($a), 'program' => $this->show($p)];
        }
        $result['only_access'] = array_map(fn ($r) => $this->show($r), $pairs['access']);
        $result['only_program'] = array_map(fn ($r) => $this->show($r), $pairs['program']);
        $result['totals'] = $this->totals($access, $program);

        return $result;
    }

    private function isTemplate(array $header): bool
    {
        foreach (MicroinvestWorkbook::HEADER as $c => $title) {
            if (trim($header[$c] ?? '') !== $title) {
                return false;
            }
        }

        return true;
    }

    // ------------------------------------------------------------------ четене

    /** @return array{0: list<array>, 1: list<array{line: int, message: string}>, 2: list<string>} */
    private function readAccess(array $rows): array
    {
        $out = [];
        $invalid = [];
        $odd = [];   // колона => [брой, първи ред]
        foreach ($rows as $i => $row) {
            if ($i === 0 || implode('', array_map('trim', $row)) === '') {
                continue;
            }
            $line = $i + 1;
            foreach (self::FIXED as $c => [$letter, $expected]) {
                if (trim($row[$c] ?? '') !== $expected) {
                    $odd[$letter] ??= [0, $line];
                    $odd[$letter][0]++;
                }
            }

            $cents = $this->cents($row[0] ?? '');
            $accounts = $this->split(trim($row[1] ?? ''));
            $dates = array_map(fn ($c) => $this->date($row[$c] ?? ''), [2, 8, 14]);
            $message = match (true) {
                $cents === null => 'amount',
                $accounts === null => 'accounts',
                in_array(null, $dates, true) => 'date',
                default => null,
            };
            if ($message !== null) {
                $invalid[] = ['line' => $line, 'message' => __('export.compare.invalid.'.$message)];

                continue;
            }
            $date = count(array_unique($dates)) === 1 ? $dates[0] : implode(' / ', $dates);
            $out[] = $this->row($line, $cents, $accounts[0], $accounts[1], $date, trim($row[9] ?? ''), trim($row[6] ?? ''));
        }

        $warnings = [];
        foreach (self::FIXED as [$letter, $expected]) {
            if (isset($odd[$letter])) {
                $warnings[] = __('export.compare.warnings.column', ['column' => $letter,
                    'expected' => $expected === '' ? __('export.compare.warnings.empty') : '„'.$expected.'“', 'count' => $odd[$letter][0], 'line' => $odd[$letter][1]]);
            }
        }

        return [$out, $invalid, $warnings];
    }

    private function readProgram(ExportBatch $batch): array
    {
        $data = $this->rows->build($batch);
        $date = $data['month']->format('d.m.Y');

        return array_map(fn ($r) => $this->row(null, $r['cents'], $r['debit'], $r['credit'], $date, $r['basis'], $r['document']), $data['rows']);
    }

    /** Редът, обърнат към положителна сума (отрицателна сума с разменени сметки е същото). */
    private function row(?int $line, int $cents, string $debit, string $credit, string $date, string $basis, string $document): array
    {
        $flipped = $cents < 0;

        return ['line' => $line, 'written' => [$cents, $debit.'-'.$credit], 'flipped' => $flipped, 'cents' => abs($cents),
            'debit' => $flipped ? $credit : $debit, 'credit' => $flipped ? $debit : $credit, 'date' => $date, 'basis' => $basis, 'document' => $document];
    }

    private function show(array $row): array
    {
        return ['line' => $row['line'], 'cents' => $row['written'][0], 'accounts' => $row['written'][1], 'date' => $row['date'],
            'basis' => $row['basis'], 'document' => $row['document']];
    }

    /** Сума в евроцентове: число („500“, „48.2“) или текст („1 234,56 €“). */
    private function cents(string $value): ?int
    {
        $value = str_replace([' ', "\u{00A0}", '€'], '', trim($value));
        if (str_contains($value, ',')) {
            $value = str_replace(',', '.', str_replace('.', '', $value));
        }
        if (! preg_match('/^-?\d+(\.\d+)?([eE]-?\d+)?$/', $value)) {
            return null;
        }

        return (int) round((float) $value * 100);
    }

    /** Дата като число на Excel или текст дд.мм.гггг → „дд.мм.гггг“. */
    private function date(string $value): ?string
    {
        $value = trim($value);
        if (preg_match('/^\d+(\.0+)?$/', $value)) {
            return CarbonImmutable::create(1899, 12, 30, 0, 0, 0, 'UTC')->addDays((int) $value)->format('d.m.Y');
        }
        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $value, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return sprintf('%02d.%02d.%04d', $m[1], $m[2], $m[3]);
        }

        return null;
    }

    /**
     * „дебит-кредит“ → [дебит, кредит]. Тирето може да е и в аналитиката
     * (например абонатен номер „0012345-1“), затова делим там, където след
     * тирето започва сметка (три цифри).
     */
    private function split(string $accounts): ?array
    {
        $offset = 0;
        while (($pos = strpos($accounts, '-', $offset)) !== false) {
            $debit = substr($accounts, 0, $pos);
            $credit = substr($accounts, $pos + 1);
            if (preg_match('#^\d{3}(/|$)#', $debit) && preg_match('#^\d{3}(/[^/]+)*$#', $credit)) {
                return [$debit, $credit];
            }
            $offset = $pos + 1;
        }

        return null;
    }

    // ------------------------------------------------------------------ съпоставяне

    /** @return array{pairs: list<array{0: string, 1: array, 2: array}>, access: list<array>, program: list<array>} */
    private function pair(array $access, array $program): array
    {
        $pairs = [];
        foreach (self::ROUNDS as $kind => $fields) {
            $key = fn (array $r) => implode("\x1F", array_map(fn ($f) => (string) $r[$f], $fields));
            $waiting = [];
            foreach ($program as $i => $p) {
                $waiting[$key($p)][] = $i;
            }
            foreach ($access as $j => $a) {
                $k = $key($a);
                if (! empty($waiting[$k])) {
                    $i = array_shift($waiting[$k]);
                    $pairs[] = [$kind, $a, $program[$i], $a['line']];
                    unset($access[$j], $program[$i]);
                }
            }
        }
        usort($pairs, fn ($x, $y) => $x[3] <=> $y[3]);

        return ['pairs' => array_map(fn ($p) => array_slice($p, 0, 3), $pairs), 'access' => array_values($access), 'program' => array_values($program)];
    }

    // ------------------------------------------------------------------ сборове

    private function totals(array $access, array $program): array
    {
        $sums = [];
        foreach (['access' => $access, 'program' => $program] as $side => $rows) {
            foreach ($rows as $r) {
                foreach (['debit' => $r['debit'], 'credit' => $r['credit']] as $column => $account) {
                    $synthetic = explode('/', $account)[0];
                    foreach ([[$synthetic, null], [$synthetic, $account]] as [$top, $full]) {
                        $slot = &$sums[$top];
                        if ($full !== null) {
                            $slot = &$sums[$top]['details'][$full];
                        }
                        $slot[$side.'_'.$column] = ($slot[$side.'_'.$column] ?? 0) + $r['cents'];
                        unset($slot);
                    }
                }
            }
        }
        ksort($sums, SORT_STRING);

        $line = function (string $account, array $s): array {
            $v = fn ($k) => $s[$k] ?? 0;

            return ['account' => $account, 'access_debit' => $v('access_debit'), 'access_credit' => $v('access_credit'),
                'program_debit' => $v('program_debit'), 'program_credit' => $v('program_credit'),
                'difference' => ($v('access_debit') - $v('access_credit')) - ($v('program_debit') - $v('program_credit'))];
        };
        $out = [];
        foreach ($sums as $account => $s) {
            $details = $s['details'] ?? [];
            ksort($details, SORT_STRING);
            $out[] = $line((string) $account, $s) + ['details' => array_map(fn ($a) => $line((string) $a, $details[$a]), array_keys($details))];
        }

        return $out;
    }
}
