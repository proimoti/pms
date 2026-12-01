<?php

namespace App\Models;

use App\Enums\PartyKind;
use App\Models\Base\Party;
use App\Models\Scopes\RegistryVisibilityScope;
use Closure;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;

/**
 * Наемател (сметка 418 в счетоводството). ЕИК само при юридическо лице и видът
 * следва ЕИК: с ЕИК е юридическо лице, без ЕИК — физическо (PROJECT.md, т. 8,
 * 01.12.2026). Видът не се избира.
 */
#[UseFactory(TenantFactory::class)]
class Tenant extends Party
{
    protected $table = 'tenants';

    protected $fillable = ['number', 'name', 'eik', 'phone', 'email', 'note'];

    protected function casts(): array
    {
        return ['kind' => PartyKind::class];
    }

    protected static function booted(): void
    {
        static::saving(function (Tenant $tenant) {
            $tenant->kind = $tenant->eik === null ? PartyKind::Individual : PartyKind::Legal;
        });
    }

    protected function eik(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => ($value = trim((string) $value)) === '' ? null : $value);
    }

    public function isLegalEntity(): bool
    {
        return $this->kind === PartyKind::Legal;
    }

    /** Обхват „само прикачените имоти“: вижда се, ако е наемател във видим договор за наем. */
    protected static function assignedScopeRule(): string|Closure
    {
        return RegistryVisibilityScope::referencedByContracts('lease_contracts', 'tenant_id', 'lease_contract_lines', 'lease_contract_id');
    }
}
