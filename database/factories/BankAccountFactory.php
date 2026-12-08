<?php

namespace Database\Factories;

use App\Models\Building;
use App\Support\Iban;
use Illuminate\Database\Eloquent\Factories\Factory;

class BankAccountFactory extends Factory
{
    public function definition(): array
    {
        return [
            'building_id' => Building::factory(),
            'bank_name' => 'Банка Тест',
            'iban' => Iban::make('BG', 'TEST915500'.fake()->unique()->numerify('########')),
            'account_holder' => 'Етажна собственост',
            'currency' => 'EUR',
            'is_default' => true,
        ];
    }
}
