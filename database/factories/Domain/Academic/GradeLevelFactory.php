<?php

declare(strict_types=1);

namespace Database\Factories\Domain\Academic;

use App\Domain\Academic\Models\GradeLevel;
use Illuminate\Database\Eloquent\Factories\Factory;

class GradeLevelFactory extends Factory
{
    protected $model = GradeLevel::class;

    private static int $sequence = 0;

    public function definition(): array
    {
        $number = $this->faker->numberBetween(1, 12);
        // Migrations seed grade_1..grade_12, so a bare "grade_{$number}"
        // key collides with the unique index; suffix a process-unique
        // sequence (key column is varchar(20)).
        $key = "grade_{$number}_".(++self::$sequence);

        return [
            'key'       => $key,
            'name'      => "الصف {$number}",
            'name_en'   => "Grade {$number}",
            'stage'     => 'secondary',
            'track'     => null,
            'is_active' => true,
        ];
    }
}
