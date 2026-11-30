<?php

namespace Database\Factories;

use App\Models\AcademicClass;
use App\Models\Campus;
use App\Models\Course;
use App\Models\Intake;
use App\Models\Room;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AcademicClass>
 */
class AcademicClassFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $startsAt = fake()->dateTimeBetween('-1 month', '+1 month');
        $endsAt = fake()->dateTimeBetween($startsAt, '+6 months');

        return [
            'campus_id' => Campus::factory(),
            'course_id' => Course::factory(),
            'intake_id' => Intake::factory(),
            'room_id' => Room::factory(),
            'code' => 'CLS-'.fake()->unique()->bothify('####-?'),
            'name' => fake()->words(3, true),
            'delivery_mode' => 'onsite',
            'starts_on' => $startsAt,
            'ends_on' => $endsAt,
            'capacity' => fake()->numberBetween(10, 40),
            'status' => 'draft',
        ];
    }
}
