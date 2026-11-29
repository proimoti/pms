<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * Договорен депозит, попълнен от вноса на началните салда (сумата по 491,
 * 29.11.2026): за кой договор и имот и с каква сума. По него сторното знае
 * какво да върне на празно. Само добавяне.
 */
class OpeningDepositFill extends Model
{
    use AppendOnly, BelongsToCompany;

    protected $table = 'opening_deposit_fills';

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['opening_import_id' => 'integer', 'lease_contract_id' => 'integer', 'property_id' => 'integer', 'deposit' => 'decimal:2'];
    }
}
