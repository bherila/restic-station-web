<?php

namespace Database\Factories;

use App\Models\Computer;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Computer> */
class ComputerFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'key_hash' => hash('sha256', fake()->unique()->uuid()),
            'name' => fake()->word().'-laptop',
            'platform' => 'macos',
            'version' => '0.1.6',
        ];
    }
}
