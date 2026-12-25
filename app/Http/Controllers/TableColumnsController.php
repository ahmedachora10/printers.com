<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveTableColumnsRequest;
use Illuminate\Http\Response;

class TableColumnsController extends Controller
{
    /** Task 275: saved on the user, so it follows them on every device (answers 17/12). */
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
