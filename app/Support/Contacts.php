<?php

namespace App\Support;

use App\Enums\PropertyScope;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Base\Party;
use App\Models\Concerns\WorksheetRules;
use App\Models\LeaseContract;
use App\Models\OwnerContract;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Кой вижда телефона и имейла на наемателите и собствениците (PROJECT.md, т. 8,
 * 01.12.2026): администраторът на фирмата, мениджърът (четене и запис, всички
 * имоти) и служител, прикачен към имот, за който лицето има текущ или предстоящ
 * договор за наем или за управление. Бившите — само администраторът и
 * мениджърът. За всички останали са скрити навсякъде. Excel с контакти се
 * изтегля само от тях и всяко изтегляне се записва в журнала.
 */
final class Contacts
{
    /** Може ли потребителят изобщо да вижда контакти (и да тегли Excel с тях): прикаченият служител — само ако има прикачен имот. */
    public static function mayView(?User $user): bool
    {
        return $user !== null && $user->role === Role::Staff
            && ($user->is_company_admin || WorksheetRules::canManage($user)
                || ($user->property_scope === PropertyScope::Assigned && DB::table('user_properties')->where('user_id', $user->id)->exists()));
    }

    /** Вижда ли потребителят телефона и имейла на това лице. */
    public static function canSee(?User $user, ?Party $party): bool
    {
        if ($party === null || ! self::mayView($user) || (int) $user->company_id !== (int) $party->company_id) {
            return false;
        }

        return $user->is_company_admin || WorksheetRules::canManage($user) || self::attached($user, $party);
    }

    /** Стойността (телефон или имейл) или „скрито“; празно остава празно. */
    public static function show(?User $user, ?Party $party, string $field): ?string
    {
        $value = $party?->{$field};
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        return self::canSee($user, $party) ? (string) $value : __('registry.hidden');
    }

    /** Запис в журнала за изтеглен Excel с контакти: кой, кога, коя справка. */
    public static function logDownload(User $user, string $report): void
    {
        AuditLog::query()->make()->forceFill([
            'company_id' => $user->company_id,
            'user_id' => $user->id,
            'auditable_type' => 'reports',
            'auditable_id' => 0,
            'event' => 'downloaded',
            'changes' => ['report' => $report],
        ])->save();
    }

    /**
     * Има ли лицето текущ или предстоящ договор за прикачен имот на служителя
     * (01.12.2026). Текущ: действа днес и имотът е в него днес. Предстоящ:
     * започва след днес и имотът е в него. Бившите (приключил договор) — не.
     */
    private static function attached(User $user, Party $party): bool
    {
        if ($user->property_scope !== PropertyScope::Assigned) {
            return false;
        }
        $assigned = DB::table('user_properties')->where('user_id', $user->id)->pluck('property_id')->map(fn ($id) => (int) $id)->all();
        $contracts = $party instanceof Tenant
            ? LeaseContract::query()->withoutGlobalScopes()->where('tenant_id', $party->id)
            : OwnerContract::query()->withoutGlobalScopes()->where('owner_id', $party->id);

        foreach ($contracts->where('company_id', $party->company_id)->whereNull('archived_at')->get() as $contract) {
            $lines = match (true) {
                $contract->isActiveOn(today()) => $contract->linesOn(today()),
                $contract->stateOn(today()) === 'upcoming' => $contract->lines()->get(),
                default => collect(),
            };
            if ($lines->contains(fn ($line) => in_array((int) $line->property_id, $assigned, true))) {
                return true;
            }
        }

        return false;
    }
}
