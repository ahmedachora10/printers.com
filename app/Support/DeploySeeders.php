<?php

namespace App\Support;

use Faker\Factory;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Listing the available seeders and telling those fit for production from those that are not.
 *
 * A seeder is of two kinds: a reference data seeder — cities, units and permissions — is harmless
 * to rerun because it uses firstOrCreate, and a demo data seeder creates customers and invoices
 * from factories. The latter on a working branch is a disaster, so it is flagged and a second
 * confirmation is asked for before it.
 *
 * The distinction is read from the source, not from a handwritten list: any seeder that uses a
 * factory or fake(), or calls another seeder, is demo. What is in doubt counts as demo, since
 * erring on the side of caution is cheaper than the opposite.
 */
class DeploySeeders
{
    /**
     * Arabic names for those we know; a new one shows under its class name until it is named here.
     *
     * @var array<string, string>
     */
    private const LABELS = [
        'RolesAndPermissionsSeeder' => 'الأدوار والصلاحيات',
        'CitySeeder' => 'المدن',
        'ProductUnitSeeder' => 'وحدات القياس',
        'PaymentMethodSeeder' => 'طرق الدفع',
        'SettingSeeder' => 'الإعدادات الافتراضية',
        'BranchSeeder' => 'فروع تجريبية',
        'UserSeeder' => 'مستخدمون تجريبيون',
        'CustomerSeeder' => 'عملاء تجريبيون',
        'ProductSeeder' => 'منتجات تجريبية',
        'ProductCategorySeeder' => 'فئات منتجات تجريبية',
        'ServiceTemplateSeeder' => 'قوالب خدمات تجريبية',
        'CouponSeeder' => 'كوبونات تجريبية',
        'DatabaseSeeder' => 'الزارع الجامع (يستدعي البقية)',
    ];

    /**
     * What is preselected in the UI: permissions alone, since their absence is what breaks a screen
     * in a new release. Everything else is a decision to be made, not a default that slips by.
     *
     * @var list<string>
     */
    public const DEFAULT = ['RolesAndPermissionsSeeder'];

    private static ?bool $fakerAvailable = null;

    /**
     * A demo data seeder is impossible on the production server, not merely discouraged.
     *
     * fakerphp/faker is a dev package, and composer install --no-dev does not install it; the
     * fake() function itself is only defined if \Faker\Factory exists — see helpers.php in the
     * Laravel framework. So a factory in production falls into "Call to undefined function fake()"
     * in the middle of the deployment, after the migrations.
     */
    public static function fakerAvailable(): bool
    {
        return self::$fakerAvailable ??= class_exists(Factory::class);
    }

    /**
     * Simulates a server without dev packages — there is no way to remove faker from this machine,
     * and the guard deserves a test. null returns it to automatic detection.
     */
    public static function assumeFakerAvailable(?bool $available): void
    {
        self::$fakerAvailable = $available;
    }

    public static function unavailableReason(): string
    {
        return 'حزم التطوير غير مثبّتة هنا (composer install --no-dev)، وزارعات البيانات التجريبية تحتاج fakerphp/faker، ولا composer على الخادم ليُثبّتها.';
    }

    /**
     * Does what is requested need the dev packages installed before seeding?
     *
     * @param  list<string>  $names
     */
    public static function needsDevInstall(array $names): bool
    {
        return ! self::fakerAvailable() && self::anyDemo($names);
    }

    /**
     * What cannot be run of what was requested — asked before anything is touched.
     *
     * The absence of faker alone is no obstacle as long as composer can fetch it; the obstacle is
     * that it is absent with no way to fetch it.
     *
     * @param  list<string>  $names
     * @param  bool  $canInstall  will dev packages be installed in this deployment?
     * @return list<string> the names of the seeders that cannot run
     */
    public static function blocked(array $names, bool $canInstall = true): array
    {
        if (self::fakerAvailable() || ($canInstall && ComposerBinary::available())) {
            return [];
        }

        return collect(self::resolve($names))
            ->where('demo', true)
            ->pluck('label')
            ->values()
            ->all();
    }

    /**
     * @return list<array{name: string, class: class-string, label: string, demo: bool, runnable: bool}>
     */
    public static function all(): array
    {
        $directory = database_path('seeders');

        if (! is_dir($directory)) {
            return [];
        }

        $seeders = [];

        foreach (File::files($directory) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $name = $file->getFilenameWithoutExtension();
            $class = 'Database\\Seeders\\'.$name;

            if (! class_exists($class)) {
                continue;
            }

            $demo = self::looksLikeDemoData((string) File::get($file->getPathname()));

            $seeders[] = [
                'name' => $name,
                'class' => $class,
                'label' => self::LABELS[$name] ?? Str::headline(Str::before($name, 'Seeder')),
                'demo' => $demo,
                // Available if faker exists, or if composer can fetch it.
                'runnable' => ! $demo || self::fakerAvailable() || ComposerBinary::available(),
            ];
        }

        usort($seeders, fn (array $a, array $b): int => [$a['demo'], $a['label']] <=> [$b['demo'], $b['label']]);

        return $seeders;
    }

    /**
     * Turns names coming from outside into classes. The name is matched against what was actually
     * listed, so no class invented by the request gets through — a seeder runs with the server's
     * full privileges.
     *
     * @param  list<string>  $names
     * @return list<array{name: string, class: class-string, label: string, demo: bool, runnable: bool}>
     */
    public static function resolve(array $names): array
    {
        $known = collect(self::all())->keyBy('name');

        return collect($names)
            ->map(fn (string $name): string => trim($name))
            ->filter()
            ->unique()
            ->map(function (string $name) use ($known): array {
                $seeder = $known->get($name) ?? $known->get(class_basename($name));

                if ($seeder === null) {
                    throw new \InvalidArgumentException("زارعٌ غير معروف: {$name}");
                }

                return $seeder;
            })
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $names
     */
    public static function anyDemo(array $names): bool
    {
        return collect(self::resolve($names))->contains(fn (array $seeder): bool => $seeder['demo']);
    }

    private static function looksLikeDemoData(string $source): bool
    {
        return (bool) preg_match('/factory\s*\(|fake\s*\(\)|faker|\$this->call\s*\(/i', $source);
    }
}
