<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Внос от Access (PROJECT.md, „Внос от Access“, решено 28–29.11.2026): един
 * внос за фирма. Вносът не пише в книгата, затова няма сторно, а „Изтрий
 * вноса“ (29.11.2026): нов ред с deleted_import_id (само веднъж) и причина.
 * В access_import_records е всеки създаден запис (таблица и id), за да може
 * „Изтрий вноса“ да ги изтрие истински (изключението от правилото „без
 * триене“, само докато в книгата няма записи). Пази се само броят по таблици,
 * без лични данни.
 * Нови таблици: сегашните данни не се пипат.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->json('counts');
            $table->unsignedBigInteger('deleted_import_id')->nullable();
            $table->string('reason', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['company_id', 'id']);
            $table->unique('deleted_import_id');
            $table->foreign(['company_id', 'deleted_import_id'])->references(['company_id', 'id'])->on('access_imports')->restrictOnDelete();
            $table->foreign(['company_id', 'created_by'])->references(['company_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('access_import_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('access_import_id');
            $table->string('record_table', 64);
            $table->unsignedBigInteger('record_id');

            $table->index(['company_id', 'access_import_id']);
            $table->foreign(['company_id', 'access_import_id'])->references(['company_id', 'id'])->on('access_imports')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('access_import_records');
        Schema::dropIfExists('access_imports');
    }
};
