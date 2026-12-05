<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ръчна операция (PROJECT.md, т. 8, 05.12.2026): дата, сума, основание и
 * сметки „дебит – кредит“ с аналитиките им. Страните, които са сметки от
 * книгата (418, 408, 407, фонд, 491), получават по един запис в книгата с вид
 * „manual_operation“ и връзка към операцията; каса, банка, приход и разход не
 * са в книгата. Сторното е нов ред с reversal_of_id (само веднъж) и причина;
 * записите му са със същия вид и обратен знак. Само добавяне. Нова таблица и
 * нова колона: сегашните данни не се пипат.
 */
return new class extends Migration
{
    private const KINDS_BEFORE = "'issue', 'correction', 'manual', 'utility_paid', 'fund_income', 'fund_expense', 'manager_cost', 'payment', 'payment_reversal', 'payout', 'payout_reversal', 'opening', 'opening_reversal', 'deposit_offset', 'deposit_refund', 'deposit_income'";

    private const RULES_BEFORE = "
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
                    AND (account = '491' OR (kind = 'deposit_offset' AND account = '418'))))";

    private const ACCOUNTS = "'418', '408', '407', 'fund', '491', 'cash', 'bank', 'income', 'expense'";

    public function up(): void
    {
        Schema::create('manual_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('number');                       // пореден във фирмата („Ръчна операция № N“)
            $table->date('operated_on');
            $table->decimal('amount', 12, 2);                        // винаги положителна; знакът е от страната
            $table->string('reason', 500);                           // основание
            foreach (['debit', 'credit'] as $side) {
                $table->string($side.'_account', 10);                // 418, 408, 407, fund, 491, cash, bank, income, expense
                $table->unsignedBigInteger($side.'_lease_contract_id')->nullable();
                $table->unsignedBigInteger($side.'_owner_contract_id')->nullable();
                $table->unsignedBigInteger($side.'_property_id')->nullable();
                $table->unsignedBigInteger($side.'_utility_account_id')->nullable();
                $table->unsignedBigInteger($side.'_fund_id')->nullable();
            }
            $table->boolean('in_export');
            $table->unsignedBigInteger('reversal_of_id')->nullable(); // сторно на коя операция
            $table->string('reversal_reason', 500)->nullable();      // причината за сторното
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['company_id', 'id']);
            $table->unique(['company_id', 'number']);
            $table->unique('reversal_of_id');
            foreach (['debit', 'credit'] as $side) {
                $table->foreign(['company_id', $side.'_lease_contract_id'])->references(['company_id', 'id'])->on('lease_contracts')->restrictOnDelete();
                $table->foreign(['company_id', $side.'_owner_contract_id'])->references(['company_id', 'id'])->on('owner_contracts')->restrictOnDelete();
                $table->foreign(['company_id', $side.'_property_id'])->references(['company_id', 'id'])->on('properties')->restrictOnDelete();
                $table->foreign(['company_id', $side.'_utility_account_id'])->references(['company_id', 'id'])->on('utility_accounts')->restrictOnDelete();
                $table->foreign(['company_id', $side.'_fund_id'])->references(['company_id', 'id'])->on('funds')->restrictOnDelete();
            }
            $table->foreign(['company_id', 'reversal_of_id'])->references(['company_id', 'id'])->on('manual_operations')->restrictOnDelete();
            $table->foreign(['company_id', 'created_by'])->references(['company_id', 'id'])->on('users')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE manual_operations ADD CONSTRAINT manual_operations_check CHECK (amount > 0
            AND debit_account IN (".self::ACCOUNTS.') AND credit_account IN ('.self::ACCOUNTS.')
            AND ((reversal_of_id IS NULL) = (reversal_reason IS NULL)))');

        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->unsignedBigInteger('manual_operation_id')->nullable()->after('deposit_closing_id');
            $table->foreign(['company_id', 'manual_operation_id'])->references(['company_id', 'id'])->on('manual_operations')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE ledger_entries DROP CONSTRAINT ledger_entries_kind_check');
        DB::statement("ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_kind_check
            CHECK (kind IN (".self::KINDS_BEFORE.", 'manual_operation')".self::RULES_BEFORE."
                AND ((kind = 'manual_operation') = (manual_operation_id IS NOT NULL)))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE ledger_entries DROP CONSTRAINT ledger_entries_kind_check');
        DB::statement("ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_kind_check CHECK (kind IN (".self::KINDS_BEFORE.')'.self::RULES_BEFORE.')');
        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->dropForeign(['company_id', 'manual_operation_id']);
            $table->dropColumn('manual_operation_id');
        });
        Schema::dropIfExists('manual_operations');
    }
};
