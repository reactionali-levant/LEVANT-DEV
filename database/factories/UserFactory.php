<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected $model = User::class;

    protected static ?string $password = null;

    public function definition(): array
    {
        return [
            'name'              => fake()->name(),
            'email'             => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password'          => static::$password ??= bcrypt('password'),
            'remember_token'    => Str::random(10),
            'is_admin'          => false,
            'role'              => User::ROLE_EMPLOYEE,
            'allowed_aliases'   => null,
        ];
    }

    public function admin(): static
    {
        // Keep is_admin and role in sync — both represent admin in the codebase.
        return $this->state(fn () => [
            'is_admin' => true,
            'role'     => User::ROLE_ADMIN,
        ]);
    }

    public function unverified(): static
    {
        return $this->state(fn () => ['email_verified_at' => null]);
    }
}
