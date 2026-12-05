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
            foreach (self::ANALYTICS as $column) {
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

    /** Аналитиката на страната: договор за наем, договор за управление, имот, абонат, фонд, платена сметка (при 407). */
    public const ANALYTICS = ['lease_contract_id', 'owner_contract_id', 'property_id', 'utility_account_id', 'fund_id', 'paid_utility_bill_id'];

    /**
     * Изплащане към собственик (PROJECT.md, т. 8, 05.12.2026): дебит 408 с другата
     * страна „Каса“ или „Банка“ — и сторното му (то пази страните). Броят се като
     * изплатено, не като корекция на начисленото. Връща номерата (id) на операциите.
     */
    public static function payoutIds(): \Illuminate\Database\Query\Builder
    {
        return \Illuminate\Support\Facades\DB::table('manual_operations')->select('id')
            ->where('debit_account', ManualAccount::Owner->value)->whereIn('credit_account', [ManualAccount::Cash->value, ManualAccount::Bank->value]);
    }

    /** Условие за записите в книгата: без ръчните изплащания към собственик. */
    public static function withoutPayouts(): \Closure
    {
        return fn ($q) => $q->whereNull('manual_operation_id')->orWhereNotIn('manual_operation_id', self::payoutIds());
    }

    public function side(string $side): array
    {
        $values = [];
        foreach (self::ANALYTICS as $column) {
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
