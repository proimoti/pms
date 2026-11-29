<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Договорените депозити, попълнени от вноса на началните салда (сумата по 491,
 * 29.11.2026). Пазят се, за да може сторното да ги върне на празно, ако никой
 * не ги е променил след вноса. Само добавяне. Нова таблица: нищо не се пипа.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opening_deposit_fills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('opening_import_id');
            $table->unsignedBigInteger('lease_contract_id');
            $table->unsignedBigInteger('property_id');
            $table->decimal('deposit', 12, 2);
            $table->timestamp('created_at')->nullable();

            $table->unique(['opening_import_id', 'lease_contract_id', 'property_id'], 'opening_deposit_fills_unique');
            $table->foreign(['company_id', 'opening_import_id'])->references(['company_id', 'id'])->on('opening_imports')->restrictOnDelete();
            $table->foreign(['company_id', 'lease_contract_id'])->references(['company_id', 'id'])->on('lease_contracts')->restrictOnDelete();
            $table->foreign(['company_id', 'property_id'])->references(['company_id', 'id'])->on('properties')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opening_deposit_fills');
    }
};
