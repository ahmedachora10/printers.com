<?php

namespace App\Http\Requests\Deployment;

use App\Support\ComposerBinary;
use App\Support\DeployAccess;
use App\Support\DeploySeeders;
use App\Support\DeployTasks;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class RunTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return DeployAccess::granted($this);
    }

    /**
     * The response streams text, so the Accept header starts with text/plain and Laravel does not
     * consider it a JSON request. Errors always come back as JSON so a whole page is not pushed
     * into the output box.
     */
    protected function failedValidation(ValidatorContract $validator): void
    {
        throw new HttpResponseException(response()->json([
            'message' => 'تعذّر تشغيل الأمر.',
            'errors' => $validator->errors()->toArray(),
        ], 422));
    }

    protected function failedAuthorization(): void
    {
        throw new HttpResponseException(response()->json([
            'message' => 'لا إذن لك بتشغيل الأوامر.',
        ], 403));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Only the key is accepted; the command itself is written in DeployTasks, not here.
            'task' => ['required', 'string', Rule::in(DeployTasks::keys())],
            'branch' => ['nullable', 'integer', 'exists:branches,id'],
            'seeders' => ['array'],
            'seeders.*' => ['string', Rule::in(collect(DeploySeeders::all())->pluck('name'))],
            'demoConfirmed' => ['boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'task.in' => 'أمرٌ غير معروف.',
            'seeders.*.in' => 'زارعٌ غير معروف.',
            'branch.exists' => 'فرعٌ غير موجود.',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty() || $this->input('task') !== 'seed') {
                    return;
                }

                $seeders = $this->input('seeders', []);

                if ($seeders === []) {
                    $validator->errors()->add('seeders', 'اختر زارعاً واحداً على الأقل.');

                    return;
                }

                // The same constraints that guard deployment: what is impossible does not pass, and
                // what creates fake data does not pass without explicit confirmation — the screen
                // alone is not a sufficient guard.
                if (($blocked = DeploySeeders::blocked($seeders, ComposerBinary::available())) !== []) {
                    $validator->errors()->add(
                        'seeders',
                        'زارعات متعذّرة هنا ('.implode('، ', $blocked).'): '.DeploySeeders::unavailableReason()
                    );

                    return;
                }

                if (! $this->boolean('demoConfirmed') && DeploySeeders::anyDemo($seeders)) {
                    $validator->errors()->add('seeders', 'اخترتَ زارعَ بياناتٍ تجريبية — يلزم تأكيدٌ صريح قبل تشغيله.');
                }
            },
        ];
    }
}
