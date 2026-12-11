<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\WorksheetRules;
use App\Models\Scopes\RegistryVisibilityScope;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Платена битова сметка, внесена от EasyPay или ePay (PROJECT.md, т. 5.3).
 * Само се добавя: не се променя и не се трие. Частите по имоти са в
 * PaidUtilityBillPart; в книгата всяка част е запис по 407.
 */
class PaidUtilityBill extends Model
{
    use AppendOnly, WorksheetRules;

    protected $table = 'paid_utility_bills';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['paid_at' => 'immutable_datetime', 'amount' => 'decimal:2'];
    }

    /** Служител с „само прикачените“ вижда сметката, ако поне един от имотите ѝ е прикачен. */
    protected static function worksheetScopeRule(): string|Closure
    {
        return fn (Builder $builder, Model $model, User $user) => $builder->whereIn(
            $model->qualifyColumn('id'),
            fn ($query) => $query->select('paid_utility_bill_id')->from('paid_utility_bill_parts')
                ->whereIn('property_id', RegistryVisibilityScope::assignedPropertyIds($user)),
        );
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(UtilityAccount::class, 'utility_account_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class, 'import_batch_id');
    }

    public function parts(): HasMany
    {
        return $this->hasMany(PaidUtilityBillPart::class)->orderBy('id');
    }

    /** Сметка на общ абонат (няколко имота). В Микроинвест тя е една аналитика 407 (задача за експорта). */
    public function isShared(): bool
    {
        return $this->parts()->count() > 1;
    }

    /** Отмяната (10.12.2026): отменената сметка остава в историята, номерът ѝ е свободен. */
    public function cancellation(): HasOne
    {
        return $this->hasOne(PaidUtilityBillCancellation::class);
    }

    public function isCancelled(): bool
    {
        return $this->cancellation()->exists();
    }

    /** Само неотменените сметки. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('paid_utility_bill_cancellations as c')
            ->whereColumn('c.paid_utility_bill_id', $query->getModel()->qualifyColumn('id')));
    }

    /** Чака разбивка по суми: по 407 има салдо без имот (08.12.2026). */
    public function isAwaitingSplit(): bool
    {
        return app(\App\Services\Utilities\AmountSplits::class)->isAwaiting($this);
    }
}
