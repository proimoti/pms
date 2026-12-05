<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ръчна операция, стъпка 2 (PROJECT.md, т. 8, 05.12.2026):
 * - страната 407 може да посочи и платената сметка (тогава операцията се
 *   отчита и в „Неразпределени битови сметки“);
 * - известието показва ръчната операция по 418 като отделен ред: редът сочи
 *   записа в книгата, който показва (уникално — само в едно известие).
 * Нови колони: сегашните данни не се пипат.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manual_operations', function (Blueprint $table) {
            foreach (['debit', 'credit'] as $side) {
                $table->unsignedBigInteger($side.'_paid_utility_bill_id')->nullable()->after($side.'_fund_id');
                $table->foreign(['company_id', $side.'_paid_utility_bill_id'])->references(['company_id', 'id'])->on('paid_utility_bills')->restrictOnDelete();
            }
        });

        Schema::table('statement_lines', function (Blueprint $table) {
            $table->unsignedBigInteger('ledger_entry_id')->nullable()->after('utility_account_id');
            $table->unique('ledger_entry_id');
            $table->foreign(['company_id', 'ledger_entry_id'])->references(['company_id', 'id'])->on('ledger_entries')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('statement_lines', function (Blueprint $table) {
            $table->dropForeign(['company_id', 'ledger_entry_id']);
            $table->dropUnique(['ledger_entry_id']);
            $table->dropColumn('ledger_entry_id');
        });
        Schema::table('manual_operations', function (Blueprint $table) {
            foreach (['debit', 'credit'] as $side) {
                $table->dropForeign(['company_id', $side.'_paid_utility_bill_id']);
                $table->dropColumn($side.'_paid_utility_bill_id');
            }
        });
    }
};
