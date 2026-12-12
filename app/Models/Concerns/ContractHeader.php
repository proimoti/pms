<?php

namespace App\Models\Concerns;

use App\Models\Property;
use App\Services\ContractService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Общото за заглавието на договор за управление и договор за наем: номер
 * (най-голям + 1), архив само при грешно въведен договор, дати, „активен“ се
 * смята, проверка за застъпване при прекратяване и връщане от архива.
 * Моделът има връзки lines() (имотите с периоди) и extensions() (удължавания) и сам
 * дава правилото за обхват „само прикачените“ (assignedScopeRule).
 */
trait ContractHeader
{
    use HasCompanyNumber, RegistryRecord {
        RegistryRecord::archive as archiveWithoutChecks;
    }

    /** Услугата, която пази правилата на този вид договор. */
    abstract protected static function contractService(): ContractService;

    public static function bootContractHeader(): void
    {
        static::updating(function (self $contract) {
            $start = $contract->startsOn();
            if ($contract->isDirty('terminated_on') && $contract->terminated_on !== null
                && $start !== null && $contract->terminated_on->lte($start)) {
                throw ValidationException::withMessages(['terminated_on' => __('contracts.messages.terminated_before_start')]);
            }

            // След удължаване с анекс срокът е този от последното удължаване:
            // направо се поправя само дотогава (PROJECT.md, „Обхват и договори“).
            if ($contract->isDirty('end_on')) {
                $latest = $contract->extensions()->withoutGlobalScopes()->orderByDesc('end_on')->value('end_on');
                if ($latest !== null && $contract->end_on?->toDateString() !== CarbonImmutable::parse($latest)->toDateString()) {
                    throw ValidationException::withMessages(['end_on' => __('contracts.messages.end_on_locked')]);
                }
            }
        });

        // Отмяна на прекратяване или връщане от архива може да застъпи друг договор.
        static::saved(function (self $contract) {
            if ($contract->wasChanged('terminated_on')
                || ($contract->wasChanged('archived_at') && $contract->archived_at === null)) {
                static::contractService()->ensurePropertiesAreFree($contract);
            }
        });
    }

    public function initializeContractHeader(): void
    {
        $this->mergeCasts([
            'signed_on' => 'immutable_date',
            'end_on' => 'immutable_date',
            'terminated_on' => 'immutable_date',
        ]);
    }

    /** Записът и проверките след него са едно цяло: при отказ нищо не остава. */
    public function save(array $options = [])
    {
        return DB::transaction(fn () => parent::save($options));
    }

    /** Договор с начисления не се архивира (PROJECT.md, т. 2 „Договори, уточнения“). */
    public function archive(): void
    {
        if ($this->hasCharges()) {
            throw ValidationException::withMessages(['archived_at' => __('contracts.messages.has_charges')]);
        }

        $this->archiveWithoutChecks();
    }

    /** Има ли договорът начисления (записи в книгата). Тогава полетата, от които зависят сумите, са заключени. */
    public function hasCharges(): bool
    {
        return $this->isNumberLocked();
    }

    /** Началото на договора = най-ранното начало на ред (имот). */
    public function startsOn(): ?CarbonImmutable
    {
        $first = $this->lines()->min('valid_from');

        return $first === null ? null : CarbonImmutable::parse($first)->startOfDay();
    }

    /** Действа ли договорът на тази дата (по подразбиране днес). */
    public function isActiveOn($date = null): bool
    {
        if ($this->isArchived()) {
            return false;
        }

        $day = CarbonImmutable::parse($date ?? today())->startOfDay();

        if ($this->terminated_on !== null && $day->gte($this->terminated_on)) {
            return false;
        }

        return $this->linesOn($day)->isNotEmpty();
    }

    /** Състоянието за екраните: archived, terminated, active, upcoming или empty. */
    public function stateOn($date = null): string
    {
        $day = CarbonImmutable::parse($date ?? today())->startOfDay();

        return match (true) {
            $this->isArchived() => 'archived',
            $this->terminated_on !== null && $day->gte($this->terminated_on) => 'terminated',
            $this->isActiveOn($day) => 'active',
            ($start = $this->startsOn()) !== null && $start->gt($day) => 'upcoming',
            default => 'empty',
        };
    }

    /**
     * Надписът в списъците (05.12.2026): освен stateOn() различава в „Действащи“
     * изтекъл срок, договор без имот и прекратяване с бъдеща дата.
     * Връща [ключ, дата за надписа или null]. Ключове: active, expired, empty,
     * terminating, upcoming, terminated, archived.
     *
     * @return array{0: string, 1: ?CarbonImmutable}
     */
    public function screenStateOn($date = null): array
    {
        $day = CarbonImmutable::parse($date ?? today())->startOfDay();

        // Редът е важен (06.12.2026): Архивиран → Прекратен → Предстои → Без имот →
        // Прекратява се на … → Изтекъл срок → Действа. „Без имот“ е само за договори,
        // които иначе биха били в „Действащи“.
        return match (true) {
            $this->isArchived() => ['archived', null],
            $this->terminated_on !== null && $day->gte($this->terminated_on) => ['terminated', null],
            $this->isUpcomingOn($day) => ['upcoming', null],
            $this->linesOn($day)->isEmpty() => ['empty', null],
            $this->terminated_on !== null => ['terminating', $this->terminated_on],
            // Като справката „Изтекли договори“: срокът е минал, а договорът не е прекратен.
            $this->end_on !== null && $this->end_on->lt($day) => ['expired', null],
            default => ['active', null],
        };
    }

    /**
     * Към коя дата е „текущият наем / комисиона“ в картата (05.12.2026): при
     * действащ – днес; при предстоящ – от началото му; при прекратен,
     * архивиран и „Без имот“ – няма (null, „—“).
     */
    public function termsDayOn($date = null): ?CarbonImmutable
    {
        $day = CarbonImmutable::parse($date ?? today())->startOfDay();

        return match ($this->screenStateOn($day)[0]) {
            'active', 'expired', 'terminating' => $day,
            'upcoming' => $this->startsOn(),
            default => null,
        };
    }

    /**
     * Предстои: нито един имот още не е започнал, а има имоти с бъдещо начало
     * или (без нито един имот) датата на договора е в бъдещето.
     */
    private function isUpcomingOn(CarbonImmutable $day): bool
    {
        $start = $this->startsOn();

        return $start !== null ? $start->gt($day) : ($this->signed_on !== null && $this->signed_on->gt($day));
    }

    /**
     * Превключвателят над списъка на договорите (05.12.2026). Същите правила
     * като screenStateOn(), но в заявката, за да работят страниците по 50.
     */
    public function scopeShownOn(Builder $query, string $shown, $date = null): void
    {
        $day = CarbonImmutable::parse($date ?? today())->toDateString();
        $notTerminated = fn (Builder $q) => $q->whereNull($this->qualifyColumn('terminated_on'))
            ->orWhere($this->qualifyColumn('terminated_on'), '>', $day);
        // Предстои: нито един имот не е започнал, а има имоти или датата на договора е в бъдещето.
        $upcoming = fn (Builder $q) => $q->whereDoesntHave('lines', fn (Builder $line) => $line->where('valid_from', '<=', $day))
            ->where(fn (Builder $q) => $q->whereHas('lines')->orWhere($this->qualifyColumn('signed_on'), '>', $day)); // signed_on е задължителна

        match ($shown) {
            'archived' => $query->archived(),
            'terminated' => $query->active()->where($this->qualifyColumn('terminated_on'), '<=', $day),
            'upcoming' => $query->active()->where($notTerminated)->where($upcoming),
            'active' => $query->active()->where($notTerminated)->whereNot($upcoming),
            default => $query->active(),
        };
    }

    /** Редовете (имотите), които действат на датата. */
    public function linesOn($date): Collection
    {
        return $this->versionsOn($this->lines(), $date)->get();
    }

    public function lineOn(Property|int $property, $date)
    {
        $id = $property instanceof Property ? $property->id : $property;

        return $this->linesOn($date)->firstWhere('property_id', $id);
    }

    /**
     * Като isActiveOn, но от вече заредените редове (with('lines')): без заявка
     * за всеки договор в списъци (бързина, 12.12.2026).
     */
    public function isActiveOnLoaded($date = null): bool
    {
        if ($this->isArchived()) {
            return false;
        }

        $day = CarbonImmutable::parse($date ?? today())->startOfDay();

        if ($this->terminated_on !== null && $day->gte($this->terminated_on)) {
            return false;
        }

        return self::loadedVersionsOn($this->lines, $day)->isNotEmpty();
    }

    /** Като lineOn, но от вече заредените редове. */
    public function lineOnLoaded(Property|int $property, $date)
    {
        $id = $property instanceof Property ? $property->id : $property;

        return self::loadedVersionsOn($this->lines, $date)->firstWhere('property_id', $id);
    }

    /** versionsOn върху вече заредени варианти (по реда на номера, както базата ги връща). */
    public static function loadedVersionsOn(Collection $versions, $date): Collection
    {
        $day = CarbonImmutable::parse($date)->toDateString();
        $text = fn ($value) => $value === null ? null : substr($value instanceof \DateTimeInterface ? $value->format('Y-m-d') : (string) $value, 0, 10);

        return $versions->sortBy('id')
            ->filter(fn ($version) => $text($version->valid_from) <= $day && ($version->valid_to === null || $text($version->valid_to) > $day))
            ->values();
    }

    /** Вариантите, които действат на датата („от“ включително, „до“ без него). */
    protected function versionsOn($versions, $date)
    {
        $day = CarbonImmutable::parse($date)->toDateString();

        return $versions
            ->where('valid_from', '<=', $day)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>', $day));
    }
}
