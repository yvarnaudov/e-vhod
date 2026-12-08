<?php

namespace Database\Factories;

use App\Models\Building;
use App\Models\Entrance;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Entrance> */
class EntranceFactory extends Factory
{
    public function definition(): array
    {
        return [
            'building_id' => Building::factory(),
            'name' => fake()->unique()->randomElement(['А', 'Б', 'В', 'Г', 'Д', 'Е']),
            'floors_count' => fake()->numberBetween(3, 10),
            'has_elevator' => fake()->boolean(),
        ];
    }
}
