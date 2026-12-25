<?php

namespace App\Support;

use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * A small helper for dealing with external commands on shared hosting, where proc_open may be
 * disabled altogether, and where git, composer and mysqldump are not in their usual places.
 * Everything here returns null instead of throwing, so the deployment goes on and reports what it
 * could not do rather than stopping.
 */
class Shell
{
    /**
     * Does the PHP configuration allow running external processes at all?
     */
    public static function available(): bool
    {
        if (! function_exists('proc_open')) {
            return false;
        }

        $disabled = array_map(
            fn (string $function): string => trim($function),
            explode(',', (string) ini_get('disable_functions'))
        );

        return ! in_array('proc_open', $disabled, true);
    }

    /**
     * A tool's location on the server: we try the known paths first and then ask the shell.
     *
     * @param  list<string>  $fallbacks
     */
    public static function locate(string $binary, array $fallbacks = []): ?string
    {
        foreach ($fallbacks as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        if (! self::available()) {
            return null;
        }

        try {
            $result = Process::timeout(15)->run('command -v '.escapeshellarg($binary));
        } catch (Throwable) {
            return null;
        }

        if ($result->failed()) {
            return null;
        }

        $path = trim(strtok($result->output(), "\n") ?: '');

        return $path !== '' ? $path : null;
    }
}
