<?php

namespace App\Actions\System;

use Illuminate\Support\Facades\Cache;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Pushes a long task's output to the browser as it is written.
 *
 * Two doors share it: the full deployment and single commands. The lock between them is one on
 * purpose — a migration run in one tab while a deployment runs in another leaves the tree in a
 * state nobody can describe.
 */
class StreamConsoleAction
{
    public const LOCK = 'deploy:running';

    /**
     * @param  callable(OutputInterface): int  $work  Returns the exit code
     * @param  array<string, mixed>  $context  Added to the activity log
     */
    public function handle(
        callable $work,
        array $context = [],
        string $logName = 'deploy',
        string $doneMarker = '== اكتمل النشر ==',
        string $failMarker = '== فشل النشر ==',
        string $busyMessage = 'هناك نشرٌ قيد التنفيذ الآن.',
    ): StreamedResponse {
        $lock = Cache::lock(self::LOCK, max(60, (int) config('deploy.lock_seconds')));

        abort_if(! $lock->get(), 409, $busyMessage);

        return response()->stream(function () use ($lock, $work, $context, $logName, $doneMarker, $failMarker): void {
            // The connection may be cut by a proxy or the browser, and the work cannot stand being
            // chopped halfway, so continue even if whoever asked for it has left.
            @set_time_limit(0);
            ignore_user_abort(true);

            // Release output buffering so each line arrives as soon as it is written, and no proxy
            // cuts the connection over a long silence. Under the command line — that is, in tests —
            // the buffer belongs to someone else, so leave it alone.
            if (! app()->runningInConsole()) {
                while (ob_get_level() > 0) {
                    ob_end_flush();
                }

                ob_implicit_flush(true);
            }

            $output = new StreamOutput(fopen('php://output', 'w'), StreamOutput::VERBOSITY_NORMAL, false);

            try {
                $status = $work($output);
            } catch (Throwable $e) {
                // The work sometimes throws instead of returning a code — a backup that stumbles,
                // for example. The message is written to the stream, not an error page, since the
                // headers were sent long ago.
                $output->writeln('');
                $output->writeln($e->getMessage());
                $status = 1;
            } finally {
                $lock->release();
            }

            activity($logName)
                ->withProperties($context + ['status' => $status])
                ->log(($context['task'] ?? 'نشر').($status === 0 ? ' — نجح' : ' — فشل'));

            echo PHP_EOL.($status === 0 ? $doneMarker : $failMarker).PHP_EOL;
        }, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
