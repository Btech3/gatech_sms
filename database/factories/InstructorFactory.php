<?php

namespace Database\Factories;

use App\Models\Instructor;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Instructor>
 */
class InstructorFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'staff_id' => fake()->unique()->bothify('STAFF-####'),
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => fake()->numerify('###########'),
            'qualifications' => [fake()->randomElement(['BSc Education', 'MSc Mathematics', 'PGDE'])],
            'specialisation' => fake()->jobTitle(),
            'employment_type' => fake()->randomElement(['Full-time', 'Part-time', 'Contract']),
            'start_date' => fake()->date(),
            'status' => 'active',
        ];
    }
}
