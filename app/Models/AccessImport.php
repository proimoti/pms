<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Вносът от Access (PROJECT.md, „Внос от Access“, 28–29.11.2026): един за
 * фирма; „Изтрий вноса“ е нов ред с deleted_import_id. Само добавяне. В „counts“ е само
 * броят на внесените записи по таблици.
 */
class AccessImport extends Model
{
    use AppendOnly, BelongsToCompany;

    protected $table = 'access_imports';

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['counts' => 'array', 'deleted_import_id' => 'integer', 'created_by' => 'integer'];
    }

    /** Действащият внос на фирмата (неизтрит) или null. */
    public static function active(): ?self
    {
        return static::query()->whereNull('deleted_import_id')
            ->whereNotIn('id', static::query()->whereNotNull('deleted_import_id')->select('deleted_import_id'))->first();
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
