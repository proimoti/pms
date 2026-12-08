<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Общ абонат „по суми“ (08.12.2026): проверките на книгата допускат
 *
 * - запис по 407 без имот, без фонд и без договор — само ако е свързан с
 *   платена сметка и е от вида „платена сметка“ или „разбивка“. Проверката
 *   вижда само реда, не и абоната: че абонатът е „по суми“, пазят вносът и
 *   „Преразпредели по суми“ в кода;
 * - новия вид „utility_split“: по 407 на сметка, без фонд и без договор.
 *
 * Сегашните записи не се пипат; проверките стават само по-широки.
 */
return new class extends Migration
{
    private const KINDS = "'issue', 'correction', 'manual', 'utility_paid', 'fund_income', 'fund_expense', 'manager_cost', 'payment', 'payment_reversal', 'payout', 'payout_reversal', 'opening', 'opening_reversal', 'deposit_offset', 'deposit_refund', 'deposit_income', 'manual_operation'";

    private const RULES = "
                AND (kind <> 'utility_paid' OR (account = '407' AND paid_utility_bill_id IS NOT NULL AND fund_id IS NULL))
                AND (kind <> 'fund_expense' OR (account = '407' AND fund_id IS NOT NULL AND paid_utility_bill_id IS NOT NULL AND amount > 0))
                AND (kind <> 'fund_income' OR (account = '407' AND fund_id IS NOT NULL AND amount < 0))
                AND (kind <> 'manager_cost' OR (account = '407' AND fund_id IS NULL AND property_id IS NOT NULL
                    AND paid_utility_bill_id IS NOT NULL AND utility_decision_id IS NOT NULL))
                AND (kind NOT IN ('payment', 'payment_reversal') OR (account = '418' AND payment_id IS NOT NULL AND type = 'payment'))
                AND (kind <> 'payment' OR amount < 0) AND (kind <> 'payment_reversal' OR amount > 0)
                AND (kind NOT IN ('payout', 'payout_reversal') OR (account = '408' AND owner_payout_id IS NOT NULL AND type = 'payment'))
                AND (kind <> 'payout' OR amount < 0) AND (kind <> 'payout_reversal' OR amount > 0)
                AND (kind NOT IN ('opening', 'opening_reversal') OR (account IN ('418', '491', '407') AND opening_import_id IS NOT NULL))
                AND (kind NOT IN ('deposit_offset', 'deposit_refund', 'deposit_income') OR (deposit_closing_id IS NOT NULL AND type = 'deposit'
                    AND (account = '491' OR (kind = 'deposit_offset' AND account = '418'))))
                AND ((kind = 'manual_operation') = (manual_operation_id IS NOT NULL))";

    private const ACCOUNTS = "(account IN ('418', '491') AND lease_contract_id IS NOT NULL AND owner_contract_id IS NULL AND property_id IS NOT NULL AND fund_id IS NULL)
                OR (account = '408' AND owner_contract_id IS NOT NULL AND property_id IS NOT NULL AND fund_id IS NULL)
                OR (account = '407' AND owner_contract_id IS NULL AND property_id IS NOT NULL AND fund_id IS NULL)
                OR (account = '407' AND owner_contract_id IS NULL AND lease_contract_id IS NULL AND property_id IS NULL AND fund_id IS NOT NULL)";

    public function up(): void
    {
        DB::statement('ALTER TABLE ledger_entries DROP CONSTRAINT ledger_entries_account_check');
        DB::statement("ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_account_check
            CHECK (".self::ACCOUNTS."
                OR (account = '407' AND owner_contract_id IS NULL AND lease_contract_id IS NULL AND property_id IS NULL AND fund_id IS NULL
                    AND paid_utility_bill_id IS NOT NULL AND kind IN ('utility_paid', 'utility_split')))");

        DB::statement('ALTER TABLE ledger_entries DROP CONSTRAINT ledger_entries_kind_check');
        DB::statement("ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_kind_check
            CHECK (kind IN (".self::KINDS.", 'utility_split')".self::RULES."
                AND (kind <> 'utility_split' OR (account = '407' AND fund_id IS NULL AND paid_utility_bill_id IS NOT NULL AND lease_contract_id IS NULL)))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE ledger_entries DROP CONSTRAINT ledger_entries_kind_check');
        DB::statement("ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_kind_check CHECK (kind IN (".self::KINDS.')'.self::RULES.')');

        DB::statement('ALTER TABLE ledger_entries DROP CONSTRAINT ledger_entries_account_check');
        DB::statement('ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_account_check CHECK ('.self::ACCOUNTS.')');
    }
};
