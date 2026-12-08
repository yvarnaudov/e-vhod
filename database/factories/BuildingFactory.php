<?php

namespace Database\Factories;

use App\Models\Building;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Building> */
class BuildingFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => 'Блок '.fake()->numberBetween(1, 200),
            'address' => 'ул. '.fake()->streetName().' '.fake()->buildingNumber(),
            'city' => fake()->city(),
        ];
    }
}
