<?php

namespace Database\Factories;

use App\Models\Tenant;

/** @extends PartyFactory<Tenant> */
class TenantFactory extends PartyFactory
{
    protected $model = Tenant::class;

    /** Юридическо лице с измислен ЕИК (видът следва ЕИК). */
    public function legal(): static
    {
        return $this->state(fn (array $attributes) => [
            'name' => 'Тест '.fake()->lastName().' ООД',
            'eik' => fake()->numerify('#########'),
        ]);
    }
}
