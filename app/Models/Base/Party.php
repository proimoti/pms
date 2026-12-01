<?php

namespace App\Models\Base;

use App\Models\Concerns\HasCompanyNumber;
use App\Models\Concerns\RegistryRecord;
use App\Models\Scopes\RegistryVisibilityScope;
use Closure;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Общото за собственик и наемател (PROJECT.md, т. 2 „Регистър, полета“, и т. 8,
 * 01.12.2026): номер, име, телефон, имейл, бележка. Без ЕГН, адрес и МОЛ. ЕИК и
 * вид има само наемателят (Tenant). Имената не са уникални.
 */
abstract class Party extends Model
{
    use HasCompanyNumber, HasFactory, RegistryRecord;

    protected $fillable = ['number', 'name', 'phone', 'email', 'note'];

    /** В журнала телефонът и имейлът са само в скрит вид (01.12.2026). */
    protected array $auditMasked = ['phone' => 'phone', 'email' => 'email'];

    /** По подразбиране служител с „само прикачените имоти“ не ги вижда. Собственикът и наемателят го сменят: виждат се през договорите. */
    protected static function assignedScopeRule(): string|Closure
    {
        return RegistryVisibilityScope::NONE;
    }

    /**
     * Ключ за „подобно име“ (01.12.2026): малки букви, без препинателни знаци и
     * кавички, думите подредени (разменените имена дават същия ключ).
     */
    public static function similarityKey(string $name): string
    {
        $words = preg_split('/\s+/u', trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($name))), -1, PREG_SPLIT_NO_EMPTY);
        sort($words);

        return implode(' ', $words);
    }

    /** Без интервали в началото и края и без двойни интервали вътре. */
    public static function normalizeName(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name));
    }

    protected function name(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => $value === null ? null : self::normalizeName($value));
    }
}
