<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\DeductionReason;
use App\Models\EmployeeDeduction;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeDeduction>
 */
class EmployeeDeductionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'branch_id' => Branch::factory(),
            'amount' => fake()->randomFloat(2, 25, 500),
            // الأسباب تبذرها الهجرة؛ «حالات أخرى» (تطلب شرحاً) لا تُختار عشوائياً.
            'deduction_reason_id' => fn () => DeductionReason::where('requires_note', false)->inRandomOrder()->value('id'),
            'reason_note' => null,
            'deducted_by' => User::factory(),
            'deducted_at' => now(),
            'notes' => fake()->optional()->sentence(),
        ];
    }
}
