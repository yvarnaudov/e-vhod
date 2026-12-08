<?php

namespace Database\Factories;

use App\Models\Building;
use App\Models\Unit;
use App\Models\UnitType;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Unit> */
class UnitFactory extends Factory
{
    public function definition(): array
    {
        return [
            'building_id' => Building::factory(),
            'unit_type_id' => fn () => UnitType::query()->where('code', 'apartment')->value('id')
                ?? UnitType::create(['code' => 'apartment', 'name' => 'Апартамент'])->getKey(),
            'number' => (string) fake()->unique()->numberBetween(1, 500),
            'floor' => fake()->numberBetween(1, 8),
            'area' => fake()->randomFloat(2, 30, 120),
            'ideal_parts' => fake()->randomFloat(6, 0.5, 5),
        ];
    }
}
