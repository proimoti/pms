<?php

namespace App\Models;

use App\Enums\ManualAccount;
use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Ръчна операция (PROJECT.md, т. 8, 05.12.2026): дата, сума, основание и
 * сметки „дебит – кредит“ с аналитиките им. Страните от книгата са записи в
 * ledger_entries с връзка към операцията. Сторното е отделен ред с
 * reversal_of_id и причина. Само добавяне.
 */
class ManualOperation extends Model
{
    use AppendOnly, BelongsToCompany;

    protected $table = 'manual_operations';

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        $casts = ['operated_on' => 'immutable_date', 'amount' => 'decimal:2', 'in_export' => 'boolean', 'number' => 'integer',
            'reversal_of_id' => 'integer', 'created_by' => 'integer'];
        foreach (['debit', 'credit'] as $side) {
            foreach (['lease_contract_id', 'owner_contract_id', 'property_id', 'utility_account_id', 'fund_id'] as $column) {
                $casts[$side.'_'.$column] = 'integer';
            }
        }

        return $casts;
    }

    public function debitAccount(): ManualAccount
    {
        return ManualAccount::from($this->debit_account);
    }

    public function creditAccount(): ManualAccount
    {
        return ManualAccount::from($this->credit_account);
    }

    /** Аналитиката на страната: [договор за наем, договор за управление, имот, абонат, фонд]. */
    public function side(string $side): array
    {
        $values = [];
        foreach (['lease_contract_id', 'owner_contract_id', 'property_id', 'utility_account_id', 'fund_id'] as $column) {
            $values[$column] = $this->{$side.'_'.$column};
        }

        return $values;
    }

    public function isReversal(): bool
    {
        return $this->reversal_of_id !== null;
    }

    public function isReversed(): bool
    {
        return $this->reversal()->exists();
    }

    /** Сторното на тази операция, ако има. */
    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reversal_of_id');
    }

    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }
}
