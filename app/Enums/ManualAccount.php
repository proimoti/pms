<?php

namespace App\Enums;

/**
 * Сметките на ръчната операция (PROJECT.md, т. 8, 05.12.2026): тези, които
 * програмата познава. Първите пет са в книгата; каса, банка, приход
 * (излишъци) и разход (липси) са само в експорта (сметките от настройките).
 */
enum ManualAccount: string
{
    case Tenant = '418';     // договор за наем / имот
    case Owner = '408';      // договор за управление / имот
    case Utility = '407';    // абонат (с един или няколко имота) / имот
    case Fund = 'fund';      // фонд
    case Deposit = '491';    // договор за наем / имот
    case Cash = 'cash';
    case Bank = 'bank';
    case Income = 'income';   // приход – излишъци
    case Expense = 'expense'; // разход – липси

    /** Сметка от книгата ли е. */
    public function inLedger(): bool
    {
        return $this->ledgerAccount() !== null;
    }

    /** Сметката в книгата (фондът е 407 с връзка към фонда). */
    public function ledgerAccount(): ?LedgerAccount
    {
        return match ($this) {
            self::Tenant => LedgerAccount::Tenant,
            self::Owner => LedgerAccount::Owner,
            self::Utility, self::Fund => LedgerAccount::Utility,
            self::Deposit => LedgerAccount::Deposit,
            default => null,
        };
    }

    /** Знакът на дебита в книгата: 418, 407 и фондът се увеличават, 408 и 491 намаляват. Кредитът е обратен. */
    public function debitSign(): int
    {
        return in_array($this, [self::Owner, self::Deposit], true) ? -1 : 1;
    }

    /** Видът начисление на записа в книгата. */
    public function chargeType(): ?ChargeType
    {
        return match ($this) {
            self::Tenant => ChargeType::Other,
            self::Owner => ChargeType::Owner,
            self::Utility, self::Fund => ChargeType::Utility,
            self::Deposit => ChargeType::Deposit,
            default => null,
        };
    }

    /** Каса или банка: тогава по подразбиране операцията не влиза в експорта. */
    public function isMoney(): bool
    {
        return $this === self::Cash || $this === self::Bank;
    }

    /** Основанието се вижда от клиента в портала (418, 408, 491). */
    public function shownInPortal(): bool
    {
        return in_array($this, [self::Tenant, self::Owner, self::Deposit], true);
    }

    public function label(): string
    {
        return __('manual.accounts.'.$this->value);
    }
}
