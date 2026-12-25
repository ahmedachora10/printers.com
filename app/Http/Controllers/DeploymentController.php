<?php

namespace App\Http\Controllers;

use App\Actions\System\StreamDeployAction;
use App\Http\Requests\Deployment\RunDeploymentRequest;
use App\Models\User;
use App\Notifications\DeployUnlockAttemptsNotification;
use App\Support\ComposerBinary;
use App\Support\DeployAccess;
use App\Support\DeployPreferences;
use App\Support\DeploySeeders;
use App\Support\PhpBinary;
use App\Support\Shell;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The deployment screen: a super admin picks what to run, then watches the output being written.
 *
 * The screen drives the very command that runs from the command line, not a copy of it, so what is
 * read here is what happens there. Everything the screen sends is validated on the server: the
 * screen makes choosing easier but holds no authority.
 */
class DeploymentController extends Controller
{
    public function index(Request $request): Response
    {
        // Whoever lacks permission is not turned away: they are shown the token screen, which is
        // meant for them.
        if (! DeployAccess::granted($request)) {
            return Inertia::render('deployment/unlock', [
                'appName' => (string) config('app.name'),
                // An anonymous visitor is always shown the form: knowing that the server has no
                // token is information useful to them alone, so it is limited to those signed in.
                'configured' => DeployAccess::revealsConfiguration($request)
                    ? DeployAccess::configured()
                    : true,
            ]);
        }

        return Inertia::render('deployment/index', [
            'environment' => $this->environment(),
            'seeders' => DeploySeeders::all(),
            'preferences' => DeployPreferences::load(),
            'history' => $this->history(),
            // A token holder may be a visitor without an account, and there is no way to give them
            // a layout showing the menu of an app they never entered; nor any need for them to see
            // its map.
            'standalone' => ! DeployAccess::isSuperAdmin($request),
            'unlockedByToken' => DeployAccess::unlockedBySession($request),
        ]);
    }

    public function unlock(Request $request): RedirectResponse
    {
        $request->validate(['token' => ['required', 'string']]);

        if (! DeployAccess::matches((string) $request->input('token'))) {
            activity('deploy')
                ->withProperties(['ip' => $request->ip(), 'agent' => $request->userAgent()])
                ->log('محاولة فتح شاشة النشر بمفتاحٍ خاطئ');

            $this->alertOnRepeatedFailures($request);

            throw ValidationException::withMessages([
                // An anonymous visitor is not told the server has no token either; both errors look
                // the same to them.
                'token' => DeployAccess::revealsConfiguration($request) && ! DeployAccess::configured()
                    ? 'لا مفتاح نشرٍ مضبوطٌ على هذا الخادم.'
                    : 'المفتاح غير صحيح.',
            ]);
        }

        DeployAccess::unlock($request);

        activity('deploy')
            ->withProperties(['ip' => $request->ip()])
            ->log('فُتحت شاشة النشر بالمفتاح');

        return to_route('deployment.index');
    }

    public function lock(Request $request): RedirectResponse
    {
        DeployAccess::lock($request);

        return to_route('deployment.index');
    }

    public function run(RunDeploymentRequest $request, StreamDeployAction $deploy): StreamedResponse
    {
        $data = $request->validated();

        $options = $data['options'] ?? [];
        $seeders = $data['seeders'] ?? [];
        $branch = $data['branch'] ?? null;

        DeployPreferences::remember($options, $seeders, $branch);

        return $deploy->handle($this->commandOptions($data, $options, $seeders, $branch), [
            'ip' => $request->ip(),
            'via' => DeployAccess::isSuperAdmin($request) ? 'ui' : 'ui-token',
            'user' => $request->user()?->name,
        ]);
    }

    /**
     * Repeated knocking on the token is throttled and logged, but throttling refuses without
     * telling anyone, and the log is only read after something happens. So the news is raised to
     * the super admins on reaching the limit, once per window so the alert does not become noise.
     *
     * Counted per address, so the attempts of an admin who forgot their token are not mixed with
     * others.
     */
    private function alertOnRepeatedFailures(Request $request): void
    {
        $threshold = (int) config('deploy.ui.unlock_alert_threshold');
        $window = (int) config('deploy.ui.unlock_alert_window');

        if ($threshold <= 0 || $window <= 0) {
            return;
        }

        $key = 'deploy-unlock-failures:'.$request->ip();
        $attempts = (int) Cache::get($key, 0) + 1;

        Cache::put($key, $attempts, now()->addMinutes($window));

        // Exactly at the limit: below it is too early, and above it repeats news already told.
        if ($attempts !== $threshold) {
            return;
        }

        $admins = User::query()
            ->whereHas('roles', fn ($query) => $query->where('name', 'super-admin'))
            ->get();

        if ($admins->isEmpty()) {
            return;
        }

        Notification::send($admins, new DeployUnlockAttemptsNotification(
            (string) $request->ip(),
            $attempts,
            $window,
        ));
    }

    /**
     * Translates the screen's choices into command options. The screen marks what it wants, while
     * the command listens for what is skipped, so the negation happens here in one place instead of
     * being scattered.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, bool>  $options
     * @param  list<string>  $seeders
     * @return array<string, mixed>
     */
    private function commandOptions(array $data, array $options, array $seeders, ?string $branch): array
    {
        $enabled = fn (string $key): bool => (bool) ($options[$key] ?? true);

        $command = ['--force' => true];

        foreach ([
            'pull' => '--skip-pull',
            'composer' => '--skip-composer',
            'backup' => '--skip-backup',
            'migrate' => '--skip-migrations',
            'maintenance' => '--skip-maintenance',
            'health' => '--skip-health',
        ] as $key => $flag) {
            if (! $enabled($key)) {
                $command[$flag] = true;
            }
        }

        if (! $enabled('rollback')) {
            $command['--no-rollback'] = true;
        }

        if (! $enabled('seed') || $seeders === []) {
            $command['--skip-seed'] = true;
        } else {
            $command['--seeders'] = implode(',', $seeders);

            // Confirmation happened in validation; this is what opens the door for the command.
            if (DeploySeeders::anyDemo($seeders)) {
                $command['--allow-demo-seeders'] = true;
            }
        }

        if (! empty($data['dryRun'])) {
            $command['--dry-run'] = true;
        }

        if ($branch !== null && $branch !== '') {
            $command['--branch'] = $branch;
        }

        if (! empty($data['assets'])) {
            $command['--assets'] = $data['assets'];
        }

        return $command;
    }

    /**
     * @return array<string, mixed>
     */
    private function environment(): array
    {
        $php = PhpBinary::describe();
        $problem = PhpBinary::misconfigured();

        return [
            'name' => (string) config('app.name'),
            'env' => (string) config('app.env'),
            'url' => (string) config('app.url'),
            'php' => PHP_VERSION,
            // The interpreter used to run subprocesses — it may differ from the one serving the
            // request itself, the usual source of trouble on cPanel.
            'phpBinary' => $php['path'],
            'phpBinaryVersion' => $php['version'],
            'phpBinarySource' => $php['source'],
            'phpBinaryOk' => $problem === null && ($php['versionId'] === null || $php['versionId'] >= PhpBinary::MINIMUM),
            'phpBinaryNote' => $problem,
            // What decides the demo seeder's fate: faker is already there, or composer can fetch it
            // in this deployment.
            'fakerInstalled' => DeploySeeders::fakerAvailable(),
            'composerAvailable' => ComposerBinary::available(),
            'database' => (string) config('database.default'),
            'branch' => $this->git(['rev-parse', '--abbrev-ref', 'HEAD']),
            'commit' => $this->git(['rev-parse', '--short', 'HEAD']),
            'committedAt' => $this->git(['log', '-1', '--format=%cd', '--date=format:%Y-%m-%d %H:%M']),
        ];
    }

    /**
     * @param  list<string>  $arguments
     */
    private function git(array $arguments): ?string
    {
        $binary = Shell::locate('git', ['/usr/bin/git', '/usr/local/bin/git']);

        if ($binary === null) {
            return null;
        }

        try {
            $result = Process::path(base_path())->timeout(15)->run([$binary, ...$arguments]);
        } catch (Throwable) {
            return null;
        }

        return $result->successful() ? trim($result->output()) : null;
    }

    /**
     * @return list<array{id: int, description: string, status: int|null, via: string|null, user: string|null, at: string|null}>
     */
    private function history(): array
    {
        return Activity::query()
            ->where('log_name', 'deploy')
            ->latest()
            ->limit(8)
            ->get()
            ->map(fn (Activity $activity): array => [
                'id' => $activity->id,
                'description' => (string) $activity->description,
                'status' => $activity->properties['status'] ?? null,
                'via' => $activity->properties['via'] ?? null,
                'user' => $activity->properties['user'] ?? null,
                'at' => $activity->created_at?->format('Y-m-d H:i'),
            ])
            ->all();
    }
}
