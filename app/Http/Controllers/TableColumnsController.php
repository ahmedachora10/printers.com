<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveTableColumnsRequest;
use Illuminate\Http\Response;

class TableColumnsController extends Controller
{
    /** تاسك 275: يُحفظ على المستخدم فيتبعه على كل جهاز (أجوبة 17/12). */
    public function __invoke(SaveTableColumnsRequest $request): Response
    {
        $user = $request->user();
        $user->forceFill(['table_columns' => [
            ...$user->table_columns ?? [],
            $request->validated('table') => $request->safe()->only(['order', 'hidden']),
        ]])->save();

        return response()->noContent();
    }
}
