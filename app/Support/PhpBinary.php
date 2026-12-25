<?php

namespace App\Support;

use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Which PHP interpreter is used when the deployment runs an external process.
 *
 * On cPanel the name `php` on the path may be 7.4 or 8.2 while the site runs on 8.3, and an alias
 * does not help: cron does not read interactive shell files, so the scheduled tasks alone land on
 * the wrong version. So the path is pinned here explicitly.
 *
 * The order: what is set in the environment first — the server's owner knows their server best —
 * then the known ea-php83 locations, then whatever is found on the path, and lastly the interpreter
 * running now.
 */
class PhpBinary
{
    /** The lowest version the application accepts. */
    public const MINIMUM = 80300;

    /** @var array{path: string, version: string|null, versionId: int|null, source: string}|null */
    private static ?array $resolved = null;

    /**
     * The usual locations of PHP 8.3 on cPanel and CloudLinux hosting.
     *
     * @var list<string>
     */
    private const CANDIDATES = [
        '/opt/cpanel/ea-php83/root/usr/bin/php',
        '/opt/cpanel/ea-php84/root/usr/bin/php',
        '/opt/alt/php83/usr/bin/php',
        '/usr/local/bin/ea-php83',
        '/usr/local/bin/php83',
    ];

    /**
     * The path external processes are run with.
     */
    public static function path(): string
    {
        return self::describe()['path'];
    }

    /**
     * What the search settled on, and where it came from — for display and for the preflight check.
     *
     * @return array{path: string, version: string|null, versionId: int|null, source: string}
     */
    public static function describe(): array
    {
        return self::$resolved ??= self::discover();
    }

    /**
     * Was a path set in the environment and turned out to be unfit? A wrong explicit setting is
     * reported rather than silently bypassed, otherwise we would deploy on an interpreter other
     * than the one asked for.
     */
    public static function misconfigured(): ?string
    {
        $configured = trim((string) config('deploy.php_binary'));

        if ($configured === '') {
            return null;
        }

        if (! self::executable($configured)) {
            return "DEPLOY_PHP_BINARY يشير إلى ملفٍّ غير موجود أو غير قابل للتنفيذ: {$configured}";
        }

        $versionId = self::versionId($configured);

        if ($versionId !== null && $versionId < self::MINIMUM) {
            return "DEPLOY_PHP_BINARY نسخته أقدم من المطلوب (8.3): {$configured}";
        }

        return null;
    }

    /**
     * The line to copy and paste when the command is run with the wrong interpreter — and the one
     * to write in cron. The path is absolute at both ends, so it depends on neither a folder nor an
     * alias.
     */
    public static function artisanCommand(string $command = 'app:deploy'): string
    {
        return self::path().' '.base_path('artisan').' '.$command;
    }

    /** Recomputed in tests after switching the setting. */
    public static function forget(): void
    {
        self::$resolved = null;
    }

    /**
     * @return array{path: string, version: string|null, versionId: int|null, source: string}
     */
    private static function discover(): array
    {
        $configured = trim((string) config('deploy.php_binary'));

        if ($configured !== '' && self::executable($configured)) {
            return self::describeBinary($configured, 'DEPLOY_PHP_BINARY');
        }

        foreach (self::CANDIDATES as $candidate) {
            if (! self::executable($candidate)) {
                continue;
            }

            $versionId = self::versionId($candidate);

            // An interpreter we found ourselves is only taken if it proves fit; one set in the
            // environment is taken as is and reported on in the preflight check.
            if ($versionId === null || $versionId >= self::MINIMUM) {
                return self::describeBinary($candidate, 'الاستضافة');
            }
        }

        foreach (['php83', 'ea-php83'] as $name) {
            $found = Shell::locate($name);

            if ($found !== null && (self::versionId($found) ?? self::MINIMUM) >= self::MINIMUM) {
                return self::describeBinary($found, 'المسار');
            }
        }

        return [
            'path' => PHP_BINARY,
            'version' => PHP_VERSION,
            'versionId' => PHP_VERSION_ID,
            'source' => 'المُفسِّر الحالي',
        ];
    }

    /**
     * @return array{path: string, version: string|null, versionId: int|null, source: string}
     */
    private static function describeBinary(string $path, string $source): array
    {
        $versionId = self::versionId($path);

        return [
            'path' => $path,
            'version' => self::version($path),
            'versionId' => $versionId,
            'source' => $source,
        ];
    }

    private static function executable(string $path): bool
    {
        return is_file($path) && is_executable($path);
    }

    private static function version(string $binary): ?string
    {
        return self::ask($binary, 'echo PHP_VERSION;');
    }

    private static function versionId(string $binary): ?int
    {
        $id = self::ask($binary, 'echo PHP_VERSION_ID;');

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * We ask the interpreter about itself. If proc_open is blocked on the server this returns null,
     * so the path is taken at face value rather than refusing what we cannot check.
     */
    private static function ask(string $binary, string $code): ?string
    {
        if (! Shell::available()) {
            return null;
        }

        try {
            $result = Process::timeout(15)->run([$binary, '-r', $code]);
        } catch (Throwable) {
            return null;
        }

        return $result->successful() ? trim($result->output()) : null;
    }
}
