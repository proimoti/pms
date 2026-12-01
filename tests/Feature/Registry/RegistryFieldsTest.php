<?php

namespace Tests\Feature\Registry;

use App\Enums\PartyKind;
use App\Models\Broker;
use App\Models\Owner;
use App\Models\Property;
use App\Models\PropertyType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Полетата на регистъра (PROJECT.md, т. 2 „Регистър, полета“ и „уточнения“). */
class RegistryFieldsTest extends TestCase
{
    use RefreshDatabase;

    private User $alpha;

    private User $beta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->alpha = User::factory()->create();
        $this->beta = User::factory()->create();
        $this->actingAs($this->alpha);
    }

    public function test_property_has_a_structured_address_type_area_and_broker(): void
    {
        $type = PropertyType::factory()->create(['name' => 'Апартамент']);
        $broker = Broker::factory()->create();

        $property = Property::factory()->create([
            'property_type_id' => $type->id,
            'broker_id' => $broker->id,
            'postal_code' => '1000',
            'city' => 'София',
            'district' => 'Център',
            'street' => 'ул. Измислена',
            'street_number' => '12А',
            'entrance' => 'Б',
            'floor' => '3',
            'apartment' => '7',
            'area' => '75.50',
        ])->fresh();

        $this->assertSame('Апартамент', $property->propertyType->name);
        $this->assertSame($broker->id, $property->broker->id);
        $this->assertSame(['1000', 'София', 'Център', 'ул. Измислена', '12А', 'Б', '3', '7'], [
            $property->postal_code, $property->city, $property->district, $property->street,
            $property->street_number, $property->entrance, $property->floor, $property->apartment,
        ]);
        $this->assertSame('75.50', $property->area);
    }

    public function test_area_is_optional(): void
    {
        $this->assertNull(Property::factory()->create(['area' => null])->fresh()->area);
    }

    public function test_database_rejects_a_property_type_from_another_company(): void
    {
        $this->actingAs($this->beta);
        $foreignType = PropertyType::factory()->create();
        $this->actingAs($this->alpha);
        $property = Property::factory()->create();

        $this->expectException(QueryException::class);

        DB::table('properties')->where('id', $property->id)->update(['property_type_id' => $foreignType->id]);
    }

    public function test_database_rejects_a_broker_from_another_company(): void
    {
        $this->actingAs($this->beta);
        $foreignBroker = Broker::factory()->create();
        $this->actingAs($this->alpha);
        $property = Property::factory()->create();

        $this->expectException(QueryException::class);

        DB::table('properties')->where('id', $property->id)->update(['broker_id' => $foreignBroker->id]);
    }

    /** Видът на наемателя се определя по ЕИК (PROJECT.md, т. 8, 01.12.2026): с ЕИК е юридическо лице, без ЕИК — физическо. */
    public function test_tenant_kind_follows_the_eik(): void
    {
        foreach ([Tenant::factory()] as $factory) {
            $party = $factory->create(['kind' => PartyKind::Individual, 'eik' => '000000000'])->fresh();
            $this->assertSame([PartyKind::Legal, '000000000'], [$party->kind, $party->eik]);

            $party->update(['eik' => null]);
            $this->assertSame(PartyKind::Individual, $party->fresh()->kind);

            $party->update(['eik' => '']);
            $this->assertSame([PartyKind::Individual, null], [$party->fresh()->kind, $party->fresh()->eik]);

            $party = $factory->create(['kind' => PartyKind::Legal, 'eik' => null])->fresh();
            $this->assertSame(PartyKind::Individual, $party->kind);
        }
    }

    public function test_database_requires_eik_exactly_for_a_legal_tenant(): void
    {
        foreach ([Tenant::factory()] as $factory) {
            $individual = $factory->create();
            $legal = $factory->legal()->create();

            foreach ([[$individual, ['eik' => '000000000']], [$individual, ['kind' => 'legal']], [$legal, ['eik' => null]], [$legal, ['kind' => 'individual']]] as [$party, $change]) {
                try {
                    DB::table($party->getTable())->where('id', $party->id)->update($change);
                    $this->fail("{$party->getTable()}: ".json_encode($change).' трябваше да бъде отказано.');
                } catch (QueryException $e) {
                    $this->assertStringContainsString('kind_eik_check', $e->getMessage());
                }
            }
        }
    }

    /** Без адрес (и седалище) и без МОЛ при собствениците и наемателите (01.12.2026). */
    public function test_owners_and_tenants_have_no_address_or_manager(): void
    {
        $gone = ['manager_name', 'country', 'postal_code', 'city', 'district', 'street', 'street_number', 'entrance', 'floor', 'apartment'];
        foreach (['owners', 'tenants'] as $table) {
            foreach ($gone as $column) {
                $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn($table, $column), "{$table}.{$column}");
            }
        }
        $this->assertSame([], array_intersect($gone, (new Owner)->getFillable()));
        $this->assertSame([], array_intersect($gone, (new Tenant)->getFillable()));
    }

    /** Собствениците нямат ЕИК и вид (01.12.2026): вижда се само от типа на договора за управление. */
    public function test_owners_have_no_eik_and_no_kind(): void
    {
        foreach (['eik', 'kind'] as $column) {
            $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('owners', $column), "owners.{$column}");
            $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('tenants', $column), "tenants.{$column}");
        }
        $this->assertNotContains('eik', (new Owner)->getFillable());
        $owner = Owner::factory()->create(['name' => 'Тест Собственик ООД'])->fresh();
        $this->assertSame(['Тест Собственик ООД', null], [$owner->name, $owner->getAttribute('kind')]);
    }

    public function test_names_are_not_unique(): void
    {
        Owner::factory()->create(['name' => 'Иван Измислен']);
        Owner::factory()->create(['name' => 'Иван Измислен']);

        $this->assertSame(2, Owner::query()->where('name', 'Иван Измислен')->count());
    }
}
