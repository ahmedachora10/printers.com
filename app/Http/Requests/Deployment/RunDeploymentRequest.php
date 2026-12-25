<?php

namespace App\Http\Requests\Deployment;

use App\Support\ComposerBinary;
use App\Support\DeployAccess;
use App\Support\DeploySeeders;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class RunDeploymentRequest extends FormRequest
{
    /**
     * The screen shows the token form to those without permission, whereas this route executes, so
     * it answers with an explicit 403: showing a form to a request that wants to start a deployment
     * makes no sense.
     */
    public function authorize(): bool
    {
        return DeployAccess::granted($this);
    }

    /**
     * This route is called with fetch rather than an Inertia visit, so the default response to a
     * validation error — a redirect returning the whole page — used to reach the UI as a successful
     * (200) response, pushing an entire HTML page into the output box.
     *
     * The Accept header cannot be relied on: expectsJson() reads its first type, which here is
     * text/plain because a successful deployment streams text. So the shape is forced here.
     */
    protected function failedValidation(ValidatorContract $validator): void
    {
        throw new HttpResponseException(response()->json([
            'message' => 'تعذّر بدء النشر.',
            'errors' => $validator->errors()->toArray(),
        ], 422));
    }

    protected function failedAuthorization(): void
    {
        throw new HttpResponseException(response()->json([
            'message' => 'لا إذن لك بتشغيل النشر.',
        ], 403));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'dryRun' => ['boolean'],
            'branch' => ['nullable', 'string', 'max:100', 'regex:/^[\w.\/-]+$/'],
            'assets' => ['nullable', 'url', 'max:2048'],

            'options' => ['array'],
            'options.pull' => ['boolean'],
            'options.composer' => ['boolean'],
            'options.backup' => ['boolean'],
            'options.migrate' => ['boolean'],
            'options.seed' => ['boolean'],
            'options.maintenance' => ['boolean'],
            'options.health' => ['boolean'],
            'options.rollback' => ['boolean'],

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
            'seeders.*.in' => 'زارعٌ غير معروف.',
            'branch.regex' => 'اسم فرعٍ غير صالح.',
            'assets.url' => 'رابط الأصول غير صالح.',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                // Seeder names are matched by the `in` rule first; if one fails it, there is no
                // point asking whether an unknown one is a demo seeder.
                if ($validator->errors()->isNotEmpty() || ! $this->boolean('options.seed', true)) {
                    return;
                }

                $seeders = $this->input('seeders', []);

                // The absence of faker is solved by installing dev packages in the composer step;
                // the blocker is that step being switched off or composer missing from the server.
                $canInstall = $this->boolean('options.composer', true) && ComposerBinary::available();

                if (($blocked = DeploySeeders::blocked($seeders, $canInstall)) !== []) {
                    $validator->errors()->add(
                        'seeders',
                        'زارعات متعذّرة هنا ('.implode('، ', $blocked).'): '.DeploySeeders::unavailableReason()
                    );

                    return;
                }

                // The second confirmation is required by the server, not the screen alone: the
                // browser's "confirm" button is bypassed by a crafted request, and a demo data
                // seeder on a working branch cannot be undone.
                if (! $this->boolean('demoConfirmed') && DeploySeeders::anyDemo($seeders)) {
                    $validator->errors()->add('seeders', 'اخترتَ زارعَ بياناتٍ تجريبية — يلزم تأكيدٌ صريح قبل تشغيله.');
                }
            },
        ];
    }
}
