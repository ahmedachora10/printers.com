<?php

namespace App\Console\Commands;

use App\Actions\System\BackupDatabaseAction;
use App\Support\Bytecode;
use App\Support\ComposerBinary;
use App\Support\DeploySeeders;
use App\Support\PhpBinary;
use App\Support\SeederRunner;
use App\Support\Shell;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use ZipArchive;

class DeployCommand extends Command
{
    use ConfirmableTrait;

    protected $signature = 'app:deploy
        {--branch= : الفرع الذي يُسحب من المستودع (افتراضاً الفرع الحالي)}
        {--assets= : مسار أو رابط ملف build.zip الذي بنته GitHub Actions}
        {--skip-pull : تخطّي سحب الكود من المستودع}
        {--skip-composer : تخطّي تحديث حزم composer}
        {--skip-backup : تخطّي النسخة الاحتياطية — لا يُنصح به}
        {--skip-migrations : تخطّي هجرات قاعدة البيانات}
        {--seeders= : الزارعات المطلوبة مفصولةً بفاصلة (افتراضاً الأدوار والصلاحيات)}
        {--allow-demo-seeders : السماح بزارعات البيانات التجريبية — تخلق عملاء وفواتير وهمية}
        {--skip-seed : عدم تشغيل أي زارع}
        {--skip-health : تخطّي فحص الموقع بعد الفتح}
        {--no-rollback : عدم التراجع عن الكود والأصول إن سقطت خطوة}
        {--skip-maintenance : عدم إغلاق الموقع أثناء النشر}
        {--keep-backups=10 : عدد النسخ الاحتياطية المحتفظ بها}
        {--secret= : كلمة تجاوز وضع الصيانة (تُولَّد عشوائياً إن أُهملت)}
        {--dry-run : عرض الخطوات دون تنفيذها}
        {--force : تنفيذ دون سؤال تأكيدٍ في بيئة الإنتاج}';

    protected $description = 'نشر نسخةٍ جديدة من التطبيق على الخادم: سحب، حزم، أصول، نسخة احتياطية، هجرات، ذاكرة مؤقتة، طوابير';

    /** @var list<array{0: string, 1: string, 2: string}> */
    private array $summary = [];

    /** @var list<string> */
    private array $notes = [];

    /**
     * What to roll back if a step fails, in the order it happened; executed in reverse.
     *
     * @var list<array{label: string, undo: callable(): void}>
     */
    private array $rollbacks = [];

    private ?string $backupPath = null;

    private ?string $composerBinary = null;

    private bool $codeReverted = false;

    /**
     * Were dev packages installed in this deployment? If so, the seeder runs in a new process: this
     * one booted without faker, and fake() is not defined after boot.
     */
    private bool $devDependenciesInstalled = false;

    public function handle(BackupDatabaseAction $backup): int
    {
        $this->newLine();
        $this->components->info('نشر '.config('app.name'));
        $this->environmentDetails();

        $problems = $this->preflight();

        // In a dry run we report the blockers without stopping at them, since the point is for the
        // operator to see the whole picture: what will run and what stands in its way.
        if ($this->option('dry-run')) {
            foreach ($problems as $problem) {
                $this->components->warn($problem);
            }

            $this->plan();

            return $problems === [] ? self::SUCCESS : self::FAILURE;
        }

        if ($problems !== []) {
            foreach ($problems as $problem) {
                $this->components->error($problem);
            }

            return self::FAILURE;
        }

        if (! $this->confirmToProceed('سيجري النشر على بيئة الإنتاج')) {
            return self::FAILURE;
        }

        $started = microtime(true);
        $secret = (string) ($this->option('secret') ?: Str::random(32));
        $down = false;
        $failure = null;

        try {
            if (! $this->option('skip-maintenance')) {
                $this->callSilent('down', ['--secret' => $secret, '--retry' => 60]);
                $down = true;
                $this->notes[] = 'رابط تجاوز الصيانة: '.rtrim((string) config('app.url'), '/').'/'.$secret;
            }

            $this->pullCode();
            $this->installDependencies();
            $this->publishAssets();
            $this->backupDatabase($backup);
            $this->runMigrations();
            $this->runSeeders();
            $this->rebuildCaches();
            $this->restartWorkers();
        } catch (Throwable $e) {
            $failure = $e;

            $this->rollback();
        } finally {
            if ($down) {
                $this->callSilent('up');
            }
        }

        $healthy = $this->healthCheck();

        $this->report($started, $failure, $healthy);

        return $failure === null && $healthy ? self::SUCCESS : self::FAILURE;
    }

    // ── Steps ─────────────────────────────────────────────────────────────

    private function pullCode(): void
    {
        if ($this->option('skip-pull')) {
            $this->skipped('سحب الكود', 'بطلبٍ من المُشغِّل');

            return;
        }

        if (! is_dir(base_path('.git'))) {
            $this->skipped('سحب الكود', 'المجلد ليس مستودع git');

            return;
        }

        $git = Shell::locate('git', ['/usr/bin/git', '/usr/local/bin/git']);

        if ($git === null) {
            $this->skipped('سحب الكود', 'أداة git غير متاحة على الخادم');

            return;
        }

        $this->step('سحب الكود', function () use ($git): string {
            $branch = (string) ($this->option('branch') ?: $this->git($git, ['rev-parse', '--abbrev-ref', 'HEAD']));
            $before = $this->git($git, ['rev-parse', 'HEAD']);

            $this->git($git, ['fetch', '--prune', 'origin', $branch]);
            $this->git($git, ['pull', '--ff-only', 'origin', $branch]);

            $after = $this->git($git, ['rev-parse', 'HEAD']);

            if ($after !== $before) {
                $this->rollbacks[] = [
                    'label' => 'الكود',
                    'undo' => function () use ($git, $before): void {
                        $this->git($git, ['reset', '--hard', $before]);
                        $this->codeReverted = true;
                    },
                ];
            }

            return $branch.' @ '.substr($after, 0, 7).($after === $before ? ' (لا جديد)' : '');
        });
    }

    private function installDependencies(): void
    {
        if ($this->option('skip-composer')) {
            $this->skipped('حزم composer', 'بطلبٍ من المُشغِّل');

            return;
        }

        $composer = ComposerBinary::path();

        if ($composer === null) {
            $this->skipped('حزم composer', 'composer غير متاح — حدّث vendor يدوياً إن تغيّرت الحزم');

            return;
        }

        // The demo data seeder needs faker, a dev package. If one of those seeders is requested,
        // dev packages are installed in this deployment only.
        $withDev = ! $this->option('skip-seed') && DeploySeeders::needsDevInstall($this->seederNames());

        $this->step('حزم composer', function () use ($composer, $withDev): string {
            $this->composerInstall($composer, $withDev);
            $this->composerBinary = $composer;
            $this->devDependenciesInstalled = $withDev;

            return $withDev
                ? 'مع حزم التطوير — لأن زارعاً تجريبياً مطلوب'
                : '--no-dev، مع تحسين المُحمِّل التلقائي';
        });
    }

    private function publishAssets(): void
    {
        $source = (string) ($this->option('assets') ?? '');

        if ($source === '') {
            $this->skipped('أصول الواجهة', 'لا ملف مرفوع — نُبقي public/build كما هو');

            return;
        }

        $this->step('أصول الواجهة', function () use ($source): string {
            $archive = Str::startsWith($source, ['http://', 'https://'])
                ? $this->download($source)
                : $source;

            if (! is_file($archive)) {
                throw new RuntimeException("ملف الأصول غير موجود: {$archive}");
            }

            $extracted = public_path('build.new-'.now()->format('YmdHis'));

            $zip = new ZipArchive;

            if ($zip->open($archive) !== true) {
                throw new RuntimeException('تعذّر فتح ملف الأصول المضغوط.');
            }

            $zip->extractTo($extracted);
            $zip->close();

            $root = $this->manifestIn($extracted)
                ?? $this->manifestIn($extracted.'/build')
                ?? null;

            if ($root === null) {
                File::deleteDirectory($extracted);

                throw new RuntimeException('لم يُعثر على manifest.json داخل ملف الأصول.');
            }

            $this->stashBuild();

            rename($root, public_path('build'));
            File::deleteDirectory($extracted);

            if ($archive !== $source) {
                File::delete($archive);
            }

            return 'النسخة السابقة محفوظة في public/build.previous';
        });
    }

    private function backupDatabase(BackupDatabaseAction $action): void
    {
        if ($this->option('skip-backup')) {
            $this->skipped('نسخة احتياطية', 'بطلبٍ من المُشغِّل');

            return;
        }

        $this->step('نسخة احتياطية', function () use ($action): string {
            $path = $action->handle(keep: max(1, (int) $this->option('keep-backups')));
            $this->backupPath = $path;

            return str_replace(base_path().DIRECTORY_SEPARATOR, '', $path)
                .' ('.$this->humanSize((int) filesize($path)).')';
        });
    }

    private function runMigrations(): void
    {
        if ($this->option('skip-migrations')) {
            $this->skipped('هجرات قاعدة البيانات', 'بطلبٍ من المُشغِّل');

            return;
        }

        $this->step('هجرات قاعدة البيانات', function (): string {
            $this->callSilent('migrate', ['--force' => true]);

            return 'migrate --force';
        });
    }

    /**
     * Seeders requested after the migrations. The default is the roles and permissions seeder
     * alone: a new release may bring a permission not created yet, leaving its screen locked for
     * those entitled to it, and it is firstOrCreate so it does not touch what the admin changed.
     *
     * Any other is requested explicitly with --seeders=, and each counts as a separate step so the
     * table shows which ran and which failed.
     */
    private function runSeeders(): void
    {
        if ($this->option('skip-seed')) {
            $this->skipped('الزارعات', 'بطلبٍ من المُشغِّل');

            return;
        }

        foreach (DeploySeeders::resolve($this->seederNames()) as $seeder) {
            // The pre-check prevents this already; this is a second fence, since failing here
            // happens after the migrations, where there is no rollback.
            if (! $seeder['runnable']) {
                $this->skipped('زرع: '.$seeder['label'], DeploySeeders::unavailableReason());

                continue;
            }

            $this->step('زرع: '.$seeder['label'], function () use ($seeder): string {
                $fresh = $this->seedInFreshProcess($seeder['class']);

                return $seeder['name']
                    .($seeder['demo'] ? ' — بيانات تجريبية' : '')
                    .($fresh ? ' (عملية جديدة)' : '');
            });
        }
    }

    /**
     * Run the seeder. It is normally called in this process, unless dev packages were installed a
     * moment ago: this process booted without faker, and fake() is defined only at boot and only if
     * \Faker\Factory exists — so installing it later does not fix it, nor does the autoloader see
     * the new files. A new interpreter is opened for it that reads vendor as it now stands.
     *
     * @return bool Whether it ran in a new process
     */
    private function seedInFreshProcess(string $class): bool
    {
        if (! $this->devDependenciesInstalled || ! SeederRunner::canRunFresh()) {
            $this->callSilent('db:seed', ['--class' => $class, '--force' => true]);

            return false;
        }

        SeederRunner::runFresh($class);

        return true;
    }

    /**
     * Rebuild the command with its options as typed, so the line can be copied as is instead of
     * recalling what was passed. Global options are dropped; they are not part of the request.
     */
    private function reinvocation(): string
    {
        $global = ['help', 'quiet', 'verbose', 'version', 'ansi', 'no-ansi', 'no-interaction', 'env', 'silent'];

        $parts = ['app:deploy'];

        foreach ($this->options() as $name => $value) {
            if (in_array($name, $global, true) || $value === false || $value === null || $value === '') {
                continue;
            }

            $parts[] = $value === true ? "--{$name}" : "--{$name}=".escapeshellarg((string) $value);
        }

        return implode(' ', $parts);
    }

    private function devInstallPlanned(): bool
    {
        if ($this->option('skip-seed')) {
            return false;
        }

        try {
            return DeploySeeders::needsDevInstall($this->seederNames());
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private function plannedSeeders(): string
    {
        if ($this->option('skip-seed')) {
            return 'لا شيء';
        }

        try {
            return collect(DeploySeeders::resolve($this->seederNames()))
                ->map(fn (array $seeder): string => $seeder['label'].($seeder['demo'] ? ' ⚠' : ''))
                ->implode('، ');
        } catch (InvalidArgumentException) {
            return 'غير معروفة';
        }
    }

    /**
     * @return list<string>
     */
    private function seederNames(): array
    {
        $requested = trim((string) ($this->option('seeders') ?? ''));

        if ($requested === '') {
            return DeploySeeders::DEFAULT;
        }

        return array_values(array_filter(array_map('trim', explode(',', $requested))));
    }

    private function rebuildCaches(): void
    {
        $this->step('الذاكرة المؤقتة', function (): string {
            $this->callSilent('optimize:clear');

            if (! file_exists(public_path('storage'))) {
                try {
                    $this->callSilent('storage:link');
                } catch (Throwable) {
                    // Symlinks are forbidden on some hosts, and the files here are private anyway.
                }
            }

            $this->callSilent('optimize');

            // The new route table on disk is useless while the server's memory holds a compiled
            // copy of the old one: a newly added route stays 404 until it is invalidated.
            $flushed = Bytecode::flush();

            return 'config، routes، views، events'.($flushed ? ' — وأُبطلت الشفرة المُصرَّفة' : '');
        });
    }

    private function restartWorkers(): void
    {
        $this->step('طوابير المهام', function (): string {
            $this->callSilent('queue:restart');

            return 'أُشير للعمّال بالخروج — يلتقط cron الكود الجديد';
        });
    }

    // ── Rollback and checks ───────────────────────────────────────────────

    /**
     * Restore what can be restored: assets, then code, in reverse order. For what cannot —
     * migrations — the truth is told: here is your backup, this is the command to restore it, and
     * the decision is yours. Automatically restoring a database that lived for minutes under the
     * new release might erase a sale made in them, which is worse than a fault fixed by hand.
     */
    private function rollback(): void
    {
        if ($this->option('no-rollback')) {
            $this->notes[] = 'التراجع موقوفٌ بطلب المُشغِّل — الشجرة على حالها بعد السقوط.';

            return;
        }

        if ($this->rollbacks === []) {
            $this->notes[] = 'لا شيء يُتراجع عنه — لم يتغيّر كودٌ ولا أصول قبل السقوط.';

            return;
        }

        $this->newLine();
        $this->components->warn('التراجع عمّا تغيّر…');

        foreach (array_reverse($this->rollbacks) as $entry) {
            try {
                ($entry['undo'])();
                $this->components->twoColumnDetail('استرجاع '.$entry['label'], '<fg=green>تم</>');
            } catch (Throwable $e) {
                $this->components->twoColumnDetail('استرجاع '.$entry['label'], '<fg=red>تعذّر</>');
                $this->notes[] = 'تعذّر استرجاع '.$entry['label'].': '.$e->getMessage();
            }
        }

        // The code went back to its previous release while vendor is still on the new release's
        // lock.
        if ($this->codeReverted && $this->composerBinary !== null) {
            try {
                $this->composerInstall($this->composerBinary);
                $this->components->twoColumnDetail('استرجاع حزم composer', '<fg=green>تم</>');
            } catch (Throwable $e) {
                $this->components->twoColumnDetail('استرجاع حزم composer', '<fg=red>تعذّر</>');
                $this->notes[] = 'vendor لا يطابق الكود المُسترجَع: '.$e->getMessage();
            }
        }

        // The cache was built — or not — on code other than what is on disk now.
        try {
            $this->callSilent('optimize:clear');
            $this->callSilent('optimize');
            Bytecode::flush();
        } catch (Throwable) {
            $this->notes[] = 'تعذّرت إعادة بناء الذاكرة المؤقتة بعد التراجع — نفّذ php artisan optimize يدوياً.';
        }

        if (! $this->option('skip-migrations') && $this->backupPath !== null) {
            $this->notes[] = 'الهجرات لا تُردّ تلقائياً. النسخة: '.$this->backupPath;
            $this->notes[] = 'للاستعادة عند الحاجة: mysql -u USER -p DB < '.$this->backupPath.' (فُكّ الضغط أولاً إن كانت مضغوطة)';
        }
    }

    /**
     * A check after reopening: a database that answers and a page that returns 200. The server
     * being unable to reach its own public address is common on shared hosting, so that is a
     * warning, not a verdict.
     */
    private function healthCheck(): bool
    {
        if ($this->option('skip-health')) {
            $this->skipped('فحص الموقع', 'بطلبٍ من المُشغِّل');

            return true;
        }

        $healthy = true;

        try {
            DB::connection()->select('select 1');
            $this->components->twoColumnDetail('فحص قاعدة البيانات', '<fg=green>تُجيب</>');
        } catch (Throwable $e) {
            $this->components->twoColumnDetail('فحص قاعدة البيانات', '<fg=red>لا تُجيب</>');
            $this->notes[] = 'قاعدة البيانات لا تُجيب بعد النشر: '.$e->getMessage();
            $healthy = false;
        }

        $url = rtrim((string) config('app.url'), '/').'/up';

        try {
            $status = Http::timeout(30)->withoutVerifying()->get($url)->status();
        } catch (Throwable $e) {
            $this->components->twoColumnDetail('فحص '.$url, '<fg=yellow>تعذّر الوصول</>');
            $this->notes[] = 'لم يبلغ الخادمُ عنوانَه العام — افحص الموقع من متصفّحك: '.$e->getMessage();

            return $healthy;
        }

        if ($status >= 200 && $status < 300) {
            $this->components->twoColumnDetail('فحص '.$url, '<fg=green>'.$status.'</>');

            return $healthy;
        }

        $this->components->twoColumnDetail('فحص '.$url, '<fg=red>'.$status.'</>');
        $this->notes[] = 'الموقع مفتوحٌ لكنه يردّ '.$status.' — راجع storage/logs فوراً.';

        return false;
    }

    // ── Pre-flight checks ─────────────────────────────────────────────────

    /**
     * @return list<string>
     */
    private function preflight(): array
    {
        $problems = [];

        if ((string) config('app.key') === '') {
            $problems[] = 'APP_KEY فارغ في ملف البيئة.';
        }

        foreach (['storage', 'storage/framework', 'storage/logs', 'bootstrap/cache', 'public'] as $path) {
            if (! is_writable(base_path($path))) {
                $problems[] = "المجلد غير قابل للكتابة: {$path}";
            }
        }

        try {
            DB::connection()->getPdo();
        } catch (Throwable $e) {
            $problems[] = 'تعذّر الاتصال بقاعدة البيانات: '.$e->getMessage();
        }

        $assets = (string) ($this->option('assets') ?? '');

        if ($assets === '' && $this->manifestIn(public_path('build')) === null) {
            $problems[] = 'لا توجد أصول مبنية في public/build — مرّر ‎--assets=‎ لملف build.zip من GitHub Actions.';
        }

        // A demo data seeder on a working branch creates fake customers and invoices among the real
        // ones, indistinguishable afterwards. So it only passes on an explicit request, and a dry
        // run says so before it is executed.
        if (! $this->option('skip-seed')) {
            try {
                $demo = collect(DeploySeeders::resolve($this->seederNames()))
                    ->where('demo', true)
                    ->pluck('label');

                if ($demo->isNotEmpty() && ! $this->option('allow-demo-seeders')) {
                    $problems[] = 'زارعات بياناتٍ تجريبية مطلوبة ('.$demo->implode('، ').') — أضف ‎--allow-demo-seeders‎ إن كنت تقصدها فعلاً.';
                }

                // Even if allowed: no factories without faker. Its absence is solved by installing
                // dev packages, so the blocker is when that installation itself is impossible — the
                // composer step skipped or composer missing from the server. Stopping here before
                // the site is taken down is kinder than failing after the migrations.
                $canInstall = ! $this->option('skip-composer') && ComposerBinary::available();
                $blocked = DeploySeeders::blocked($this->seederNames(), $canInstall);

                if ($blocked !== []) {
                    $problems[] = 'زارعات متعذّرة على هذا الخادم ('.implode('، ', $blocked).'): '
                        .($this->option('skip-composer')
                            ? 'حزم التطوير غير مثبّتة، وخطوة composer متخطّاة فلا تُثبَّت.'
                            : DeploySeeders::unavailableReason());
                }
            } catch (InvalidArgumentException $e) {
                $problems[] = $e->getMessage();
            }
        }

        if (! extension_loaded('zip') && $assets !== '') {
            $problems[] = 'امتداد zip غير مُفعَّل في PHP، فلا يمكن فكّ ملف الأصول.';
        }

        if (PHP_VERSION_ID < PhpBinary::MINIMUM) {
            $problems[] = 'نسخة PHP المستعملة '.PHP_VERSION.' والتطبيق يتطلب 8.3 فأعلى.';
            $problems[] = 'أعِد التشغيل بالمُفسِّر الصحيح: '.PhpBinary::artisanCommand($this->reinvocation());
        }

        if (($misconfigured = PhpBinary::misconfigured()) !== null) {
            $problems[] = $misconfigured;
        }

        return $problems;
    }

    private function environmentDetails(): void
    {
        $this->components->twoColumnDetail('البيئة', (string) config('app.env'));
        $this->components->twoColumnDetail('العنوان', (string) config('app.url'));
        $this->components->twoColumnDetail('مُفسِّر PHP', PHP_BINARY.' ('.PHP_VERSION.')');

        $php = PhpBinary::describe();

        // Show the chosen interpreter when it differs from the running one, since that is where
        // confusion arises: a command running on one version and calling composer with another.
        if ($php['path'] !== PHP_BINARY) {
            $this->components->twoColumnDetail(
                'مُفسِّر العمليات الفرعية',
                $php['path'].($php['version'] !== null ? ' ('.$php['version'].')' : '').' — '.$php['source']
            );
        }
        $this->components->twoColumnDetail('قاعدة البيانات', (string) config('database.default'));
        $this->newLine();
    }

    private function plan(): void
    {
        $this->components->warn('عرضٌ فقط — لن يُنفَّذ شيء.');

        $assets = (string) ($this->option('assets') ?? '');

        $steps = [
            'إغلاق الموقع (down)' => ! $this->option('skip-maintenance'),
            'سحب الكود من origin' => ! $this->option('skip-pull'),
            'composer install --no-dev' => ! $this->option('skip-composer') && ! $this->devInstallPlanned(),
            'composer install مع حزم التطوير (لأجل زارعٍ تجريبي)' => ! $this->option('skip-composer') && $this->devInstallPlanned(),
            'نشر أصول الواجهة المرفوعة' => $assets !== '',
            'نسخة احتياطية لقاعدة البيانات' => ! $this->option('skip-backup'),
            'migrate --force' => ! $this->option('skip-migrations'),
            'الزارعات: '.$this->plannedSeeders() => ! $this->option('skip-seed'),
            'إعادة بناء الذاكرة المؤقتة' => true,
            'queue:restart' => true,
            'فتح الموقع (up)' => ! $this->option('skip-maintenance'),
            'فحص الموقع بعد الفتح' => ! $this->option('skip-health'),
            'التراجع إن سقطت خطوة' => ! $this->option('no-rollback'),
        ];

        foreach ($steps as $label => $enabled) {
            $this->components->twoColumnDetail($label, $enabled ? '<fg=green>سيُنفَّذ</>' : '<fg=gray>متخطّى</>');
        }
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    private function step(string $title, callable $callback): void
    {
        $started = microtime(true);

        try {
            $note = (string) $callback();
        } catch (Throwable $e) {
            $this->summary[] = [$title, '<fg=red>فشل</>', $this->elapsed($started)];
            $this->components->twoColumnDetail($title, '<fg=red>فشل</>');

            throw $e;
        }

        $this->summary[] = [$title, '<fg=green>تم</>', $this->elapsed($started)];
        $this->components->twoColumnDetail($title, '<fg=green>تم</> <fg=gray>'.$note.'</>');
    }

    private function skipped(string $title, string $reason): void
    {
        $this->summary[] = [$title, '<fg=yellow>متخطّى</>', '—'];
        $this->components->twoColumnDetail($title, '<fg=yellow>متخطّى</> <fg=gray>'.$reason.'</>');
    }

    /**
     * Move the existing public/build aside to build.previous, and register putting it back if the
     * deployment fails. We move it rather than delete it: it is the only working copy until the
     * next one succeeds.
     */
    private function stashBuild(): void
    {
        $target = public_path('build');
        $previous = public_path('build.previous');

        File::deleteDirectory($previous);

        if (! is_dir($target)) {
            return;
        }

        rename($target, $previous);

        $this->rollbacks[] = [
            'label' => 'أصول الواجهة',
            'undo' => function () use ($target, $previous): void {
                File::deleteDirectory($target);
                rename($previous, $target);
            },
        ];
    }

    private function composerInstall(string $composer, bool $withDev = false): void
    {
        ComposerBinary::install($withDev);
    }

    /**
     * @param  list<string>  $arguments
     */
    private function git(string $binary, array $arguments): string
    {
        $result = Process::path(base_path())->timeout(600)->run([$binary, ...$arguments]);

        if ($result->failed()) {
            throw new RuntimeException('فشل git '.$arguments[0].': '.trim($result->errorOutput() ?: $result->output()));
        }

        return trim($result->output());
    }

    private function download(string $url): string
    {
        $path = storage_path('app/deploy-assets-'.now()->format('YmdHis').'.zip');

        Http::timeout(300)->sink($path)->get($url)->throw();

        return $path;
    }

    private function manifestIn(string $directory): ?string
    {
        if (! is_dir($directory)) {
            return null;
        }

        $found = is_file($directory.'/manifest.json') || is_file($directory.'/.vite/manifest.json');

        return $found ? $directory : null;
    }

    private function report(float $started, ?Throwable $failure, bool $healthy): void
    {
        $this->newLine();

        foreach ($this->notes as $note) {
            $this->components->twoColumnDetail('<fg=gray>'.$note.'</>');
        }

        if ($failure !== null) {
            $this->components->error('توقّف النشر: '.$failure->getMessage());
            $this->components->warn($this->option('no-rollback')
                ? 'الموقع أُعيد فتحه، والشجرة كما تركتها الخطوة الساقطة — التراجع موقوف.'
                : 'الموقع أُعيد فتحه، وأُرجع الكود والأصول إلى ما كانا عليه.');
        } elseif (! $healthy) {
            $this->components->error('اكتملت الخطوات لكنّ فحص الموقع لم يمرّ — راجع التنبيهات أعلاه.');
        } else {
            $this->components->info('اكتمل النشر في '.$this->elapsed($started).'.');
        }

        $this->table(['الخطوة', 'الحالة', 'المدة'], $this->summary);

        $this->log($started, $failure, $healthy);
    }

    /**
     * A lasting trace in storage/logs: the output is printed for whoever launched the deployment
     * and then gone, and the first question after a fault is when it was deployed and what happened
     * in it.
     */
    private function log(float $started, ?Throwable $failure, bool $healthy): void
    {
        $context = [
            'env' => config('app.env'),
            'duration' => $this->elapsed($started),
            'healthy' => $healthy,
            'steps' => array_map(
                fn (array $row): string => $row[0].': '.strip_tags($row[1]).' ('.$row[2].')',
                $this->summary
            ),
            'notes' => $this->notes,
        ];

        if ($failure === null) {
            Log::info($healthy ? 'اكتمل النشر' : 'اكتمل النشر مع فشل الفحص', $context);

            return;
        }

        Log::error('فشل النشر: '.$failure->getMessage(), $context + [
            'exception' => $failure::class,
            'file' => $failure->getFile().':'.$failure->getLine(),
        ]);
    }

    private function elapsed(float $from): string
    {
        return number_format(microtime(true) - $from, 1).' ث';
    }

    private function humanSize(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $power = $bytes > 0 ? (int) floor(log($bytes, 1024)) : 0;
        $power = min($power, count($units) - 1);

        return number_format($bytes / (1024 ** $power), 1).' '.$units[$power];
    }
}
