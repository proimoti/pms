<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\WorksheetRules;
use App\Models\Scopes\RegistryVisibilityScope;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Отмяна на внесена платена сметка (решено 10.12.2026, PROJECT.md, т. 5.3):
 * причина, кой и кога. Само се добавя; сметката веднъж.
 */
class PaidUtilityBillCancellation extends Model
{
    use AppendOnly, WorksheetRules;

    protected $table = 'paid_utility_bill_cancellations';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['was_exported' => 'boolean'];
    }

    /** Вижда се заедно със сметката: ако поне един от имотите ѝ е прикачен. */
    protected static function worksheetScopeRule(): string|Closure
    {
        return fn (Builder $builder, Model $model, User $user) => $builder->whereIn(
            $model->qualifyColumn('paid_utility_bill_id'),
            fn ($query) => $query->select('paid_utility_bill_id')->from('paid_utility_bill_parts')
                ->whereIn('property_id', RegistryVisibilityScope::assignedPropertyIds($user)),
        );
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(PaidUtilityBill::class, 'paid_utility_bill_id');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
