<?php

namespace Database\Factories;

use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/** Общо за собственици и наематели. Само измислени данни. */
abstract class PartyFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'name' => fake()->name(),
            'phone' => fake()->numerify('0888######'),
            'email' => fake()->unique()->safeEmail(),
        ];
    }
}
