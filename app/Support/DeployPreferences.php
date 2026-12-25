<?php

namespace App\Support;

use Illuminate\Support\Facades\File;
use Throwable;

/**
 * The operator's last choices on the deployment screen, to be found checked the next time.
 *
 * A preference, not a setting: it is read to fill the screen and then shown before anything is
 * executed, so if the file is corrupted or its shape differs we fall back to the default without
 * noise. Nothing about demo data is saved from it, so that a dangerous seeder does not slip through
 * because it once did.
 */
class DeployPreferences
{
    private const KEYS = ['pull', 'composer', 'backup', 'migrate', 'seed', 'maintenance', 'health', 'rollback'];

    /**
     * @return array{options: array<string, bool>, seeders: list<string>, branch: string|null}
     */
    public static function load(): array
    {
        $defaults = [
            'options' => array_fill_keys(self::KEYS, true),
            'seeders' => DeploySeeders::DEFAULT,
            'branch' => null,
        ];

        try {
            if (! is_file($path = self::path())) {
                return $defaults;
            }

            $stored = json_decode((string) File::get($path), true);
        } catch (Throwable) {
            return $defaults;
        }

        if (! is_array($stored)) {
            return $defaults;
        }

        $known = collect(DeploySeeders::all())->pluck('name');

        return [
            'options' => collect(self::KEYS)
                ->mapWithKeys(fn (string $key): array => [
                    $key => (bool) ($stored['options'][$key] ?? true),
                ])
                ->all(),
            // A seeder removed from the repository after the last deployment is not suggested
            // again.
            'seeders' => collect($stored['seeders'] ?? DeploySeeders::DEFAULT)
                ->filter(fn ($name): bool => is_string($name) && $known->contains($name))
                ->values()
                ->all(),
            'branch' => is_string($stored['branch'] ?? null) && $stored['branch'] !== '' ? $stored['branch'] : null,
        ];
    }

    /**
     * @param  array<string, bool>  $options
     * @param  list<string>  $seeders
     */
    public static function remember(array $options, array $seeders, ?string $branch): void
    {
        try {
            File::ensureDirectoryExists(dirname(self::path()));

            File::put(self::path(), json_encode([
                'options' => collect(self::KEYS)->mapWithKeys(fn (string $key): array => [
                    $key => (bool) ($options[$key] ?? true),
                ])->all(),
                'seeders' => array_values($seeders),
                'branch' => $branch,
                'saved_at' => now()->toIso8601String(),
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } catch (Throwable) {
            // A preference is not worth failing a deployment because it was not written.
        }
    }

    private static function path(): string
    {
        return storage_path('app/deploy-options.json');
    }
}
