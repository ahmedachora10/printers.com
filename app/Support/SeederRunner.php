<?php

namespace App\Support;

use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Running a seeder in a fresh interpreter.
 *
 * Needed when faker is installed during the process itself: the fake() function is defined at boot
 * on the condition that \Faker\Factory exists, and that condition was settled before the
 * installation, while the registered class loader holds an old map that requiring autoload.php
 * again does not refresh. So the only cure is a process that reads vendor as it has become.
 *
 * Shared by the deploy command and the single commands screen, so the logic is one in both places.
 */
class SeederRunner
{
    public static function runFresh(string $class): void
    {
        $result = Process::path(base_path())
            ->timeout(1800)
            ->run([PhpBinary::path(), base_path('artisan'), 'db:seed', '--class='.$class, '--force']);

        if ($result->failed()) {
            throw new RuntimeException(
                'فشل الزارع '.class_basename($class).': '.trim($result->errorOutput() ?: $result->output())
            );
        }
    }

    /**
     * Can a new process be opened at all? Some hosts disable proc_open.
     */
    public static function canRunFresh(): bool
    {
        return Shell::available();
    }
}
