<?php

namespace App\Services\Access;

use App\Models\AccessImport;
use App\Models\Scopes\CompanyScope;
use App\Services\Charges\Ledger;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Вносът от Access (PROJECT.md, „Внос от Access“, решено 28–29.11.2026):
 *
 * - преглед: таблиците се четат и проверяват, нищо не се записва;
 * - запис: всичко или нищо, в една транзакция; само веднъж за фирмата и само
 *   докато в книгата няма записи (преди началните салда и начисленията);
 *   всеки създаден запис влиза в журнала (IBAN като „[скрито]“);
 * - „Изтрий вноса“ (вносът не пише в книгата, затова не е сторно): изтрива внесените записи истински (изключението от правилото
 *   „без триене“), само докато в книгата няма записи; кодът от телефона се
 *   проверява в контролера; изтриването се записва в журнала.
 */
final class AccessImporter
{
    /** Полета, които не се записват в журнала. */
    private const AUDIT_SKIPPED = ['id', 'company_id', 'created_at', 'updated_at'];

    private int $companyId;

    private AccessImport $import;

    private string $now;

    private array $records = [];

    private array $audit = [];

    /** id-тата на създадените записи по номера от Access. */
    private array $ids = [];

    private function companyId(): int
    {
        return CompanyScope::restrictedCompanyId() ?? throw new \LogicException('Вносът от Access иска влязъл служител на фирма.');
    }

    private function ledgerIsEmpty(int $companyId): bool
    {
        return ! DB::table('ledger_entries')->where('company_id', $companyId)->exists();
    }

    /**
     * @param  list<UploadedFile>  $files
     */
    public function preview(array $files): array
    {
        $companyId = $this->companyId();
        if (AccessImport::active() !== null) {
            throw ValidationException::withMessages(['files' => __('access.errors.already')]);
        }
        if (! $this->ledgerIsEmpty($companyId)) {
            throw ValidationException::withMessages(['files' => __('access.errors.ledger')]);
        }
        if ($files === []) {
            throw ValidationException::withMessages(['files' => __('access.errors.no_files')]);
        }

        return (new AccessPlan)->build((new AccessTables)->read($files), $companyId);
    }

    /** Запис на прегледа: всичко или нищо. */
    public function confirm(?array $preview): AccessImport
    {
        if ($preview === null || $preview['has_errors']) {
            throw ValidationException::withMessages(['files' => __('access.errors.no_preview')]);
        }

        return DB::transaction(function () use ($preview) {
            $this->companyId = $this->companyId();
            Ledger::lockCompany($this->companyId);
            if (AccessImport::active() !== null) {
                throw ValidationException::withMessages(['files' => __('access.errors.already')]);
            }
            if (! $this->ledgerIsEmpty($this->companyId)) {
                throw ValidationException::withMessages(['files' => __('access.errors.ledger')]);
            }

            $this->now = now()->toDateTimeString();
            $this->import = new AccessImport;
            $this->import->forceFill(['counts' => $preview['counts'], 'created_by' => Auth::id(), 'created_at' => now()])->save();

            try {
                $this->write($preview['plan']);
            } catch (QueryException) {
                // Например номер, зает между прегледа и записа.
                throw ValidationException::withMessages(['files' => __('access.errors.no_preview')]);
            }

            foreach (array_chunk($this->records, 500) as $chunk) {
                DB::table('access_import_records')->insert($chunk);
            }
            $this->audit[] = $this->auditRow('access_imports', $this->import->id, ['counts' => ['old' => null, 'new' => $preview['counts']]]);
            foreach (array_chunk($this->audit, 300) as $chunk) {
                DB::table('audit_log')->insert($chunk);
            }

            return $this->import;
        });
    }

    /** „Изтрий вноса“: изтрива всичко внесено, в обратен ред. */
    public function delete(?string $reason): AccessImport
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('access.errors.reason')]);
        }

        return DB::transaction(function () use ($reason) {
            $companyId = $this->companyId();
            Ledger::lockCompany($companyId);
            $import = AccessImport::active() ?? throw ValidationException::withMessages(['reason' => __('access.errors.nothing_to_delete')]);
            if (! $this->ledgerIsEmpty($companyId)) {
                throw ValidationException::withMessages(['reason' => __('access.errors.ledger_delete')]);
            }

            $records = DB::table('access_import_records')->where('company_id', $companyId)->where('access_import_id', $import->id)
                ->orderByDesc('id')->get(['record_table', 'record_id']);
            try {
                foreach ($records as $record) {
                    DB::table($record->record_table)->where('company_id', $companyId)->where('id', $record->record_id)->delete();
                }
            } catch (QueryException) {
                throw ValidationException::withMessages(['reason' => __('access.errors.linked')]);
            }

            $deletion = new AccessImport;
            $deletion->forceFill(['counts' => $import->counts, 'deleted_import_id' => $import->id, 'reason' => mb_substr($reason, 0, 500),
                'created_by' => Auth::id(), 'created_at' => now()])->save();

            $this->companyId = $companyId;
            $this->now = now()->toDateTimeString();
            DB::table('audit_log')->insert($this->auditRow('access_imports', $deletion->id, [
                'deleted_import_id' => ['old' => null, 'new' => $import->id], 'reason' => ['old' => null, 'new' => $deletion->reason],
                'deleted' => ['old' => $records->count(), 'new' => 0],
            ]));

            return $deletion;
        });
    }

    // ------------------------------------------------------------------ запис

    private function write(array $plan): void
    {
        foreach ($plan['property_types'] as $name => $id) {
            $this->ids['type'][$name] = $id ?? $this->insert('property_types', ['name' => $name, 'sort_order' => 0]);
        }
        foreach ($plan['brokers'] as $access => $broker) {
            $this->ids['broker'][$access] = $this->insert('brokers', $broker);
        }
        foreach ($plan['properties'] as $access => $p) {
            $this->ids['property'][$access] = $this->insert('properties', [
                'number' => $p['number'], 'property_type_id' => $this->ids['type'][$p['type']], 'broker_id' => $p['broker'] === null ? null : $this->ids['broker'][$p['broker']],
                'city' => $p['city'], 'street' => $p['street'], 'note' => $p['note'], 'archived_at' => $p['archived'] ? $this->now : null,
            ]);
        }
        foreach (['owners' => 'owner', 'tenants' => 'tenant'] as $table => $key) {
            foreach ($plan[$table] as $access => $party) {
                $this->ids[$key][$access] = $this->insert($table, $party);
            }
        }
        foreach ($plan['beneficiaries'] as $access => $b) {
            $this->ids['beneficiary'][$access] = $this->insert('beneficiaries', [
                'number' => $b['number'], 'name' => $b['name'], 'iban' => $b['iban'], 'owner_id' => $b['owner'] === null ? null : $this->ids['owner'][$b['owner']],
            ]);
        }
        // „Самият собственик“: следващите свободни номера.
        $taken = array_flip(array_merge(array_keys($plan['beneficiaries']),
            DB::table('beneficiaries')->where('company_id', $this->companyId)->pluck('number')->map(fn ($n) => (int) $n)->all()));
        $next = 1;
        foreach ($plan['owner_beneficiaries'] as $owner => $name) {
            while (isset($taken[$next])) {
                $next++;
            }
            $taken[$next] = true;
            $this->ids['owner_beneficiary'][$owner] = $this->insert('beneficiaries', ['number' => $next, 'name' => $name, 'owner_id' => $this->ids['owner'][$owner]]);
        }

        foreach ($plan['owner_contracts'] as $contract) {
            $this->ownerContract($contract);
        }
        foreach ($plan['lease_contracts'] as $contract) {
            $this->leaseContract($contract);
        }
        $this->utilities($plan);
    }

    private function annexes(string $table, string $foreign, int $contractId, array $dates): array
    {
        $ids = [];
        foreach ($dates as $i => $date) {
            $ids[$date] = $this->insert($table, [$foreign => $contractId, 'number' => $i + 1, 'signed_on' => $date, 'note' => __('access.annex_note')]);
        }

        return $ids;
    }

    private function ownerContract(array $c): void
    {
        $id = $this->insert('owner_contracts', [
            'number' => $c['number'], 'type' => $c['type'], 'calculation' => $c['calculation'], 'owner_id' => $c['owner'] === null ? null : $this->ids['owner'][$c['owner']],
            'signed_on' => $c['signed_on'], 'end_on' => $c['end_on'], 'terminated_on' => $c['terminated_on'],
        ]);
        $annexes = $this->annexes('owner_contract_annexes', 'owner_contract_id', $id, $c['annexes']);
        $version = fn (array $values, string $from, ?string $to, ?string $annex) => $values + [
            'owner_contract_id' => $id, 'calculation' => $c['calculation'], 'valid_from' => $from, 'valid_to' => $to,
            'annex_id' => $annex === null ? null : $annexes[$annex],
        ];
        foreach ($c['lines'] as $line) {
            $this->insert('owner_contract_lines', $version([
                'property_id' => $this->ids['property'][$line['property']], 'fixed_amount' => $c['calculation'] === 'fixed' ? $line['value'] : null,
                'closed_by_annex_id' => $line['closed'] === null ? null : $annexes[$line['closed']],
            ], $line['from'], $line['to'], $line['annex']));
        }
        foreach ($c['commissions'] as $i => $commission) {
            $this->insert('owner_contract_commissions', $version(['percent' => $commission['percent']], $commission['from'], $commission['to'], $i === 0 ? null : $commission['from']));
        }
        if ($c['calculation'] !== 'own' && $c['owner'] !== null) {
            $beneficiary = $c['beneficiary'] === null ? $this->ids['owner_beneficiary'][$c['owner']] : $this->ids['beneficiary'][$c['beneficiary']];
            $this->insert('owner_contract_payees', $version(['beneficiary_id' => $beneficiary, 'payment_method' => $c['method']], $c['start'], null, null));
        }
    }

    private function leaseContract(array $c): void
    {
        $id = $this->insert('lease_contracts', [
            'number' => $c['number'], 'tenant_id' => $this->ids['tenant'][$c['tenant']],
            'signed_on' => $c['signed_on'], 'end_on' => $c['end_on'], 'terminated_on' => $c['terminated_on'],
        ]);
        $annexes = $this->annexes('lease_contract_annexes', 'lease_contract_id', $id, $c['annexes']);
        foreach ($c['lines'] as $line) {
            $this->insert('lease_contract_lines', [
                'lease_contract_id' => $id, 'property_id' => $this->ids['property'][$line['property']], 'rent' => $line['value'], 'deposit' => '0.00',
                'valid_from' => $line['from'], 'valid_to' => $line['to'], 'annex_id' => $line['annex'] === null ? null : $annexes[$line['annex']],
                'closed_by_annex_id' => $line['closed'] === null ? null : $annexes[$line['closed']],
            ]);
        }
    }

    private function utilities(array $plan): void
    {
        foreach ($plan['providers'] as $access => $provider) {
            $kinds = array_keys($provider['kinds']);
            $this->ids['provider'][$access] = $this->insert('providers', [
                'name' => $provider['name'], 'epay_name' => $provider['name'], 'kind' => count($kinds) === 1 ? $kinds[0] : null,
            ]);
        }

        // Фондовете по номера от колоната „Фонд“ (= аналитиката 406/N), с всичките имоти на абонатите си.
        $fundNames = DB::table('funds')->where('company_id', $this->companyId)->pluck('name')->flip()->all();
        foreach ($plan['funds'] as $number => $fund) {
            $name = $fund['name'];
            for ($n = 2; isset($fundNames[$name]); $n++) {
                $name = "{$fund['name']} ({$n})";
            }
            $fundNames[$name] = true;
            $this->ids['fund'][$number] = $this->insert('funds', ['number' => $fund['number'], 'name' => $name, 'archived_at' => $fund['archived'] ? $this->now : null]);
            foreach ($fund['properties'] as $property) {
                $this->insert('fund_properties', ['fund_id' => $this->ids['fund'][$number], 'property_id' => $this->ids['property'][$property]]);
            }
        }

        foreach ($plan['utility_accounts'] as $account) {
            $propertyId = $this->ids['property'][$account['property']];
            $fundId = $account['fund'] === null ? null : $this->ids['fund'][$account['fund']];
            // Реален абонат във фонд „се плаща от фонда“: сметката не се дели (без дял).
            $fromFund = $fundId !== null && $account['billing'] === 'actual';
            $accountId = $this->insert('utility_accounts', [
                'provider_id' => $account['provider'] === null ? null : $this->ids['provider'][$account['provider']], 'fund_id' => $fundId,
                'number' => $account['number'], 'number_key' => $account['number'] === null ? null : \App\Models\UtilityAccount::numberKey($account['number']),
                'kind' => $account['kind'], 'billing' => $account['billing'], 'paid_from_fund' => $fromFund, 'fixed_amount' => $account['fixed_amount'],
                'valid_from' => AccessPlan::UTILITIES_FROM, 'archived_at' => $account['archived'] ? $this->now : null,
            ]);
            $this->insert('utility_account_properties', ['utility_account_id' => $accountId, 'property_id' => $propertyId,
                'share' => $fromFund ? null : '100.00', 'position' => 1]);
        }
    }

    /** Нов запис: в таблицата, в списъка на вноса (за изтриването) и в журнала. */
    private function insert(string $table, array $values): int
    {
        $row = $values + ['company_id' => $this->companyId, 'created_at' => $this->now, 'updated_at' => $this->now];
        $id = (int) DB::table($table)->insertGetId($row);
        $this->records[] = ['company_id' => $this->companyId, 'access_import_id' => $this->import->id, 'record_table' => $table, 'record_id' => $id];

        $changes = [];
        foreach (array_diff_key($values, array_flip(self::AUDIT_SKIPPED)) as $field => $value) {
            // IBAN скрит; телефон и имейл на собственик и наемател — само скрит вид (01.12.2026).
            $changes[$field] = ['old' => null, 'new' => match (true) {
                $field === 'iban' => '[скрито]',
                in_array($table, ['owners', 'tenants'], true) && in_array($field, ['phone', 'email'], true) => \App\Support\Mask::{$field}($value),
                default => $value,
            }];
        }
        $this->audit[] = $this->auditRow($table, $id, $changes);

        return $id;
    }

    private function auditRow(string $table, int $id, array $changes): array
    {
        return ['company_id' => $this->companyId, 'user_id' => Auth::id(), 'auditable_type' => $table, 'auditable_id' => $id,
            'event' => 'created', 'changes' => json_encode($changes, JSON_UNESCAPED_UNICODE), 'created_at' => $this->now];
    }
}
