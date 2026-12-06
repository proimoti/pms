<?php

namespace App\Http\Controllers\Contracts;

use Illuminate\Database\Eloquent\Builder;

/**
 * Списъците на договорите (05.12.2026): превключвател „Действащи · Предстоящи ·
 * Прекратени · Всички · Архивирани“ вместо „Всички · Активни · Архивирани“.
 * Изборите са в константата SHOWS на контролера; правилата са в модела
 * (ContractHeader::scopeShownOn и screenStateOn).
 */
trait ContractList
{
    protected function applyShown(Builder $query, string $shown): void
    {
        $query->shownOn($shown);
    }
}
