<?php

namespace App\Http\Requests\Agent;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * فلاتر «سجل الدفعات» في شاشة مدفوعات المناديب (تاسك 57).
 *
 * تاسك 164: المدى يُطبَّق على **الفترة المدفوع عنها** (`period_start/period_end`)
 * — دفعةٌ تتداخل فترتها مع المدى تظهر — لا على `paid_at`، بطلب العميل.
 *
 * تاسك 232: `due_*` لبطاقة «العمولات المستحقة» وحدها — أسماءٌ لا تتصادم مع فلاتر السجلّ.
 */
class AgentPaymentFilterRequest extends FormRequest
{
    /** الحقول التي يُسمح بالفرز عليها — قائمة مغلقة تمنع حقن اسم عمود. */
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
            // تاسك 245: قائمة «3,7» (فارغ = كل الفروع)، و due_agents قائمة مناديب بالصيغة نفسها.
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
