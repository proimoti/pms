<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Начин на разпределение на сметката на абоната (решено 08.12.2026):
 * „ratio“ (по съотношението, както досега) или „amounts“ (по суми: сметката
 * не се дели при вноса, а чака разбивка). Старите абонати остават „ratio“.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('utility_accounts', function (Blueprint $table) {
            $table->string('split_method', 10)->default('ratio')->after('billing');
        });
    }

    public function down(): void
    {
        Schema::table('utility_accounts', function (Blueprint $table) {
            $table->dropColumn('split_method');
        });
    }
};
