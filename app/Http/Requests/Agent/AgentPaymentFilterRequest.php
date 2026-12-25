<?php

namespace App\Http\Requests\Agent;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The "payments log" filters on the agent payments screen (Task 57).
 *
 * Task 164: the range applies to the **period paid for** (`period_start/period_end`) — a payment
 * whose period overlaps the range shows — not to `paid_at`, at the client's request.
 *
 * Task 232: `due_*` is for the "due commissions" card alone — names that do not collide with the
 * log's filters.
 */
class AgentPaymentFilterRequest extends FormRequest
{
    /** The fields sorting is allowed on — a closed list preventing column name injection. */
    public const SORTABLE = ['paid_at', 'total_rebate', 'total_invoices'];

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'agent' => ['nullable', 'integer'],
            'sort' => ['nullable', Rule::in(self::SORTABLE)],
            'dir' => ['nullable', Rule::in(['asc', 'desc'])],
            'due_from' => ['nullable', 'date_format:Y-m-d'],
            'due_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:due_from'],
            // Task 245: a "3,7" list (empty = all branches), and due_agents is a list of agents in
            // the same format.
            'due_branch' => ['nullable', 'regex:/^\d+(,\d+)*$/'],
            'due_agents' => ['nullable', 'regex:/^\d+(,\d+)*$/'],
            'due_sort' => ['nullable', Rule::in(['name', 'amount'])],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'from' => 'من تاريخ',
            'to' => 'إلى تاريخ',
        ];
    }

    /** @return list<int> */
    public function idList(string $key): array
    {
        return $this->filled($key) ? array_values(array_unique(array_map('intval', explode(',', (string) $this->input($key))))) : [];
    }

    public function sortColumn(): string
    {
        return in_array($this->input('sort'), self::SORTABLE, true)
            ? (string) $this->input('sort')
            : 'paid_at';
    }

    public function sortDirection(): string
    {
        return $this->input('dir') === 'asc' ? 'asc' : 'desc';
    }
}
