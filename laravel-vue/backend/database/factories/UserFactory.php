<?php

namespace Database\Factories;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<User> */
class UserFactory extends Factory
{
    public const PASSWORD = 'correct horse battery staple';

    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'password' => self::PASSWORD,
            'role' => UserRole::Manager,
            'is_active' => true,
        ];
    }

    public function groupAdmin(): static
    {
        return $this->state(['role' => UserRole::GroupAdmin]);
    }
}
