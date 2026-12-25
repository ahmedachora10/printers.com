<?php

namespace App\Http\Resources\Deduction;

use App\Models\DeductionReason;
use App\Models\EmployeeDeduction;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EmployeeDeduction
 */
class EmployeeDeductionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'userId' => $this->user_id,
            'userName' => $this->user?->name,
            'branchId' => $this->branch_id,
            'branchName' => $this->whenLoaded('branch', fn () => $this->branch?->name),
            'amount' => (float) $this->amount,
            'reason' => (string) $this->deduction_reason_id,
            'reasonLabel' => $this->reason->name,
            'reasonNote' => $this->reason_note,
            'reasonText' => $this->reasonLabel(),
            'deductedBy' => $this->deductedBy?->name,
            'deductedAt' => $this->deducted_at?->format('d/m/Y'),
            // Task 126: the raw value for the date field in the edit dialog — the one above is in
            // display format, which `<input type="date">` cannot read.
            'deductedAtDate' => $this->deducted_at?->format('Y-m-d'),
            'notes' => $this->notes,
            // Task 126: the edit log — old ⇒ new for what changed, by whom and when. No
            // `canUpdate`/`canDelete`: the screen is for management only and the list is limited to
            // the user's branch, so the policy holds for every row that reaches them.
            'history' => $this->relationLoaded('activities') ? $this->readableHistory() : [],
        ];
    }

    /** Labels of the editable fields (Task 126) — read in the edit log. */
    private const FIELD_LABELS = [
        'amount' => 'القيمة',
        'reason' => 'السبب',
        'deduction_reason_id' => 'السبب',
        'reason_note' => 'شرح السبب',
        'deducted_at' => 'التاريخ',
        'notes' => 'الملاحظات',
    ];

    /** The `reason` values in the activity log before Task 253. */
    private const LEGACY_REASONS = [
        'performance' => 'قصور في الأداء',
        'execution_error' => 'أخطاء في تنفيذ العمل',
        'non_compliance' => 'عدم الالتزام بالمهام والتعليمات',
        'other' => 'حالات أخرى',
    ];

    /**
     * This entry's edits line by line: the field's label with both values readable — so the UI
     * shows them as is without a second labels map.
     *
     * @return list<array<string, mixed>>
     */
    private function readableHistory(): array
    {
        $readable = fn (?string $field, mixed $value) => match (true) {
            $value === null || $value === '' => '—',
            // Anything before Task 253 was logged with the old enum value.
            $field === 'reason' => self::LEGACY_REASONS[$value] ?? $value,
            // ponytail: one query per reason change in the log — rare; batch it if it becomes
            // common.
            $field === 'deduction_reason_id' => DeductionReason::find($value)?->name ?? (string) $value,
            $field === 'deducted_at' => Carbon::parse($value)->format('d/m/Y'),
            default => (string) $value,
        };

        return $this->activities
            ->where('event', 'updated')
            ->sortByDesc('id')
            ->map(fn ($activity) => [
                'id' => $activity->id,
                'byName' => $activity->causer?->name,
                'at' => $activity->created_at->format('d/m/Y H:i'),
                'changes' => collect($activity->properties['attributes'] ?? [])
                    ->map(fn ($value, $field) => [
                        'label' => self::FIELD_LABELS[$field] ?? $field,
                        'old' => $readable($field, $activity->properties['old'][$field] ?? null),
                        'new' => $readable($field, $value),
                    ])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();
    }
}
