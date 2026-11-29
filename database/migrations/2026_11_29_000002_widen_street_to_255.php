<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Адресът („улица“) е до 255 знака (PROJECT.md, „Внос от Access“, 29.11.2026):
 * при вноса от Access целият адрес отива тук; по-дълъг е грешка, никога не
 * отива в бележката. Само се разширява: сегашните данни не се пипат.
 */
return new class extends Migration
{
    private const TABLES = ['properties', 'owners', 'tenants'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('street', 255)->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('street', 150)->nullable()->change();
            });
        }
    }
};
