<?php

namespace App\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Where composer is on the server. Shared hosting hides it in various places, and may not provide
 * it at all, so asking about it precedes any plan that depends on it.
 */
class ComposerBinary
{
    private static ?string $path = null;

    private static bool $lookedUp = false;

    /**
     * @var list<string>
     */
    private const CANDIDATES = [
        '/opt/cpanel/composer/bin/composer',
        '/usr/local/bin/composer',
        '/usr/bin/composer',
    ];

    public static function path(): ?string
    {
        if (self::$lookedUp) {
            return self::$path;
        }

        self::$lookedUp = true;

        return self::$path = Shell::locate('composer', [
            base_path('composer.phar'),
            ...self::CANDIDATES,
        ]);
    }

    public static function available(): bool
    {
        return self::path() !== null;
    }

    /**
     * Installing the packages from the lock file. Dev packages are requested when a demo seeder is
     * wanted, since faker is one of them and there is no way to fetch it alone.
     *
     * composer.phar is run with an explicit interpreter: `php` on the path on cPanel may be a
     * version the project's packages do not boot on at all.
     */
    public static function install(bool $withDev = false): void
    {
        $composer = self::path();

        if ($composer === null) {
            throw new RuntimeException('composer غير متاح على هذا الخادم.');
        }

        $home = storage_path('app/composer');
        File::ensureDirectoryExists($home);

        $binary = str_ends_with($composer, '.phar') ? [PhpBinary::path(), $composer] : [$composer];

        $result = Process::path(base_path())
            ->timeout(1200)
            ->env([
                'COMPOSER_HOME' => $home,
                'COMPOSER_MEMORY_LIMIT' => '-1',
                'COMPOSER_NO_INTERACTION' => '1',
            ])
            ->run([
                ...$binary,
                'install',
                ...($withDev ? [] : ['--no-dev']),
                '--prefer-dist',
                '--no-progress',
                '--no-interaction',
                '--optimize-autoloader',
            ]);

        if ($result->failed()) {
            throw new RuntimeException('فشل composer install: '.trim($result->errorOutput() ?: $result->output()));
        }
    }

    /** For tests: pins the search's answer — null means "no composer on this server". */
    public static function assume(?string $path): void
    {
        self::$lookedUp = true;
        self::$path = $path;
    }

    /** Back to the real search. */
    public static function forget(): void
    {
        self::$lookedUp = false;
        self::$path = null;
    }
}
