<?php

namespace App\Http\Requests\Incentive;

use App\Models\IncentivePlan;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

class PayBonusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        /** @var IncentivePlan $plan */
        $plan = $this->route('incentive_plan');

        return [
            'notes' => ['nullable', 'string', 'max:1000'],
            // Task 252: the payment date — empty = today; not in the future nor before the plan's
            // month.
            'paid_at' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:'.CarbonImmutable::create($plan->period_year, $plan->period_month, 1)->toDateString()],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'paid_at.before_or_equal' => 'تاريخ الصرف لا يكون في المستقبل.',
            'paid_at.after_or_equal' => 'تاريخ الصرف لا يسبق شهر الخطة.',
        ];
    }
}
