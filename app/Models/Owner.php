<?php

namespace App\Models;

use App\Models\Base\Party;
use App\Models\Scopes\RegistryVisibilityScope;
use Closure;
use Database\Factories\OwnerFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;

/**
 * Собственик (сметка 408 в счетоводството). Без ЕИК и вид: дали е физическо
 * или юридическо лице се вижда само от типа на договора за управление, който
 * се избира ръчно (PROJECT.md, т. 8, 01.12.2026).
 */
#[UseFactory(OwnerFactory::class)]
class Owner extends Party
{
    protected $table = 'owners';

    /** Обхват „само прикачените имоти“: вижда се, ако е собственик във видим договор за управление. */
    protected static function assignedScopeRule(): string|Closure
    {
        return RegistryVisibilityScope::referencedByContracts('owner_contracts', 'owner_id', 'owner_contract_lines', 'owner_contract_id');
    }
}
