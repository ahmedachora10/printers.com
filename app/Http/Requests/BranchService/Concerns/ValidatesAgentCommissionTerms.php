<?php

namespace App\Http\Requests\BranchService\Concerns;

use App\Enums\LineAgentCommissionTypeEnum;
use Illuminate\Validation\Validator;

/**
 * Task 153 — constraints on the agent commission type, shared by the service dialog and the agent
 * dialog.
 */
trait ValidatesAgentCommissionTerms
{
    /** @param  callable(array<string, mixed>): bool  $measured  Is this row's service priced by the meter? */
    protected function validateAgentTerms(Validator $validator, callable $measured): void
    {
        foreach ((array) $this->input('commissions') as $i => $row) {
            $type = LineAgentCommissionTypeEnum::tryFrom((string) ($row['commission_type'] ?? ''));

            if ($type === LineAgentCommissionTypeEnum::Percentage && (float) ($row['commission_value'] ?? 0) > 100) {
                $validator->errors()->add("commissions.$i.commission_value", 'النسبة يجب ألا تتجاوز 100%.');
            }

            if ($type === LineAgentCommissionTypeEnum::PerSqm && ! $measured((array) $row)) {
                $validator->errors()->add("commissions.$i.commission_type", 'عمولة وحدة القياس متاحة فقط للخدمات المسعّرة بالمتر.');
            }
        }
    }
}
