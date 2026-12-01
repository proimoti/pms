<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Защита на личните данни (PROJECT.md, т. 8, 01.12.2026): при собствениците и
 * наемателите отпадат адресът (по лична карта, и седалището на фирмите) и МОЛ.
 * Наемателите: видът се определя по ЕИК (с ЕИК е юридическо лице, без ЕИК —
 * физическо). Собствениците нямат ЕИК и вид: вижда се само от типа на договора
 * за управление. Сегашните стойности се изтриват заедно с колоните.
 */
return new class extends Migration
{
    private const DROPPED = ['manager_name', 'country', 'postal_code', 'city', 'district', 'street', 'street_number', 'entrance', 'floor', 'apartment'];

    public function up(): void
    {
        DB::statement('ALTER TABLE owners DROP CONSTRAINT owners_legal_fields_check');
        DB::statement('ALTER TABLE owners DROP CONSTRAINT owners_kind_check');
        Schema::table('owners', fn (Blueprint $table) => $table->dropColumn([...self::DROPPED, 'kind', 'eik']));

        DB::statement('ALTER TABLE tenants DROP CONSTRAINT tenants_legal_fields_check');
        DB::table('tenants')->where('eik', '')->update(['eik' => null]);
        DB::table('tenants')->update(['kind' => DB::raw("CASE WHEN eik IS NULL THEN 'individual' ELSE 'legal' END")]);
        Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn(self::DROPPED));
        DB::statement("ALTER TABLE tenants ADD CONSTRAINT tenants_kind_eik_check
            CHECK ((kind = 'legal' AND eik IS NOT NULL) OR (kind = 'individual' AND eik IS NULL))");
    }

    /** Връща колоните празни: изтритите стойности не се възстановяват. */
    public function down(): void
    {
        DB::statement('ALTER TABLE tenants DROP CONSTRAINT tenants_kind_eik_check');

        foreach (['owners', 'tenants'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                if ($name === 'owners') {
                    $table->string('kind', 20)->default('individual')->after('number');
                    $table->string('eik', 13)->nullable()->after('name');
                }
                $table->string('manager_name')->nullable()->after('eik');
                $table->char('country', 2)->default('BG')->after('manager_name');
                $table->string('postal_code', 10)->nullable()->after('country');
                $table->string('city', 100)->nullable()->after('postal_code');
                $table->string('district', 100)->nullable()->after('city');
                $table->string('street', 255)->nullable()->after('district');
                $table->string('street_number', 20)->nullable()->after('street');
                $table->string('entrance', 20)->nullable()->after('street_number');
                $table->string('floor', 20)->nullable()->after('entrance');
                $table->string('apartment', 20)->nullable()->after('floor');
            });

            if ($name === 'owners') {
                DB::statement("ALTER TABLE owners ADD CONSTRAINT owners_kind_check CHECK (kind IN ('individual', 'legal'))");
            }
            DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_legal_fields_check
                CHECK (kind = 'legal' OR (eik IS NULL AND manager_name IS NULL))");
        }
    }
};
