<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * „Отмени внесената сметка“ (решено 10.12.2026, PROJECT.md, т. 5.3).
 *
 * - отмяната е отделен запис (само се добавя): сметката не се променя;
 * - номерът на превода се освобождава: защитата от двоен внос в базата става
 *   „номер + опит“. Новата сметка със същия номер е опит 2, 3…; вносът
 *   приема номера само ако всички предишни сметки с него са отменени (под
 *   заключване на фирмата). Същото за редовете „за решение“;
 * - нов вид в книгата „utility_cancel“ (отменена сметка): обратните записи по
 *   407 на имота, без имот (сметка „по суми“) или на фонда.
 *
 * Сегашните записи не се пипат; проверките стават само по-широки.
 */
return new class extends Migration
{
    private const KINDS = "'issue', 'correction', 'manual', 'utility_paid', 'fund_income', 'fund_expense', 'manager_cost', 'payment', 'payment_reversal', 'payout', 'payout_reversal', 'opening', 'opening_reversal', 'deposit_offset', 'deposit_refund', 'deposit_income', 'manual_operation', 'utility_split'";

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
                AND ((kind = 'manual_operation') = (manual_operation_id IS NOT NULL))
                AND (kind <> 'utility_split' OR (account = '407' AND fund_id IS NULL AND paid_utility_bill_id IS NOT NULL AND lease_contract_id IS NULL))";

    private const ACCOUNTS = "(account IN ('418', '491') AND lease_contract_id IS NOT NULL AND owner_contract_id IS NULL AND property_id IS NOT NULL AND fund_id IS NULL)
                OR (account = '408' AND owner_contract_id IS NOT NULL AND property_id IS NOT NULL AND fund_id IS NULL)
                OR (account = '407' AND owner_contract_id IS NULL AND property_id IS NOT NULL AND fund_id IS NULL)
                OR (account = '407' AND owner_contract_id IS NULL AND lease_contract_id IS NULL AND property_id IS NULL AND fund_id IS NOT NULL)";

    private const WITHOUT_PROPERTY = "(account = '407' AND owner_contract_id IS NULL AND lease_contract_id IS NULL AND property_id IS NULL AND fund_id IS NULL
                    AND paid_utility_bill_id IS NOT NULL AND kind IN (%s))";

    public function up(): void
    {
        Schema::create('paid_utility_bill_cancellations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('paid_utility_bill_id');
            $table->string('reason', 500);
            $table->boolean('was_exported')->default(false); // запис от сметката беше в експорт при отмяната
            $table->unsignedBigInteger('cancelled_by');
            $table->timestamps();

            $table->unique(['company_id', 'id']);
            $table->unique('paid_utility_bill_id'); // сметката се отменя веднъж
            $table->foreign(['company_id', 'paid_utility_bill_id'], 'bill_cancellations_bill_foreign')
                ->references(['company_id', 'id'])->on('paid_utility_bills')->restrictOnDelete();
            $table->foreign(['company_id', 'cancelled_by'], 'bill_cancellations_user_foreign')
                ->references(['company_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::table('paid_utility_bills', function (Blueprint $table) {
            $table->unsignedSmallInteger('attempt')->default(1)->after('reference');
            $table->unique(['company_id', 'source', 'reference', 'attempt']);
            $table->dropUnique(['company_id', 'source', 'reference']);
        });
        Schema::table('utility_import_issues', function (Blueprint $table) {
            $table->unsignedSmallInteger('attempt')->default(1)->after('reference');
            $table->unique(['company_id', 'source', 'reference', 'attempt']);
            $table->dropUnique(['company_id', 'source', 'reference']);
        });

        DB::statement('ALTER TABLE ledger_entries DROP CONSTRAINT ledger_entries_account_check');
        DB::statement("ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_account_check
            CHECK (".self::ACCOUNTS.' OR '.sprintf(self::WITHOUT_PROPERTY, "'utility_paid', 'utility_split', 'utility_cancel'").')');

        DB::statement('ALTER TABLE ledger_entries DROP CONSTRAINT ledger_entries_kind_check');
        DB::statement("ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_kind_check
            CHECK (kind IN (".self::KINDS.", 'utility_cancel')".self::RULES."
                AND (kind <> 'utility_cancel' OR (account = '407' AND paid_utility_bill_id IS NOT NULL AND lease_contract_id IS NULL AND owner_contract_id IS NULL)))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE ledger_entries DROP CONSTRAINT ledger_entries_kind_check');
        DB::statement("ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_kind_check CHECK (kind IN (".self::KINDS.')'.self::RULES.')');

        DB::statement('ALTER TABLE ledger_entries DROP CONSTRAINT ledger_entries_account_check');
        DB::statement('ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_account_check
            CHECK ('.self::ACCOUNTS.' OR '.sprintf(self::WITHOUT_PROPERTY, "'utility_paid', 'utility_split'").')');

        Schema::table('utility_import_issues', function (Blueprint $table) {
            $table->unique(['company_id', 'source', 'reference']);
            $table->dropUnique(['company_id', 'source', 'reference', 'attempt']);
            $table->dropColumn('attempt');
        });
        Schema::table('paid_utility_bills', function (Blueprint $table) {
            $table->unique(['company_id', 'source', 'reference']);
            $table->dropUnique(['company_id', 'source', 'reference', 'attempt']);
            $table->dropColumn('attempt');
        });
        Schema::dropIfExists('paid_utility_bill_cancellations');
    }
};
