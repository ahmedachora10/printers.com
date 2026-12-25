<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Notifications\BranchSubscriptionExpiringNotification;
use App\Support\BranchNotifiables;
use Illuminate\Console\Command;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Task 228: alerts the manager of every branch whose subscription ends in 30, 15 or 7 days — run
 * daily. Rerunning on the same day does not repeat: a branch already notified with the same
 * threshold and end date is excluded.
 */
class NotifyBranchSubscriptionExpiryCommand extends Command
{
    private const THRESHOLDS = [30, 15, 7];

    protected $signature = 'branches:notify-subscription-expiry';

    protected $description = 'تنبيه مديري الفروع باقتراب انتهاء الاشتراك (قبل 30 و15 و7 أيام)';

    public function handle(): int
    {
        $branches = Branch::query()->where('is_active', true)->whereNotNull('subscription_ends_at')->get();

        $sent = 0;

        foreach ($branches as $branch) {
            $daysLeft = $branch->subscriptionDaysLeft();

            if (! in_array($daysLeft, self::THRESHOLDS, true)) {
                continue;
            }

            $endsAt = $branch->subscription_ends_at->toDateString();

            $already = DatabaseNotification::query()
                ->where('type', BranchSubscriptionExpiringNotification::class)
                ->where('data->branchId', $branch->id)
                ->where('data->endsAt', $endsAt)
                ->where('data->daysLeft', $daysLeft)
                ->exists();

            if ($already) {
                continue;
            }

            foreach (BranchNotifiables::forBranch($branch->id, ['branch-admin']) as $admin) {
                $admin->notify(new BranchSubscriptionExpiringNotification($branch->id, $branch->name, $daysLeft, $endsAt));
                $sent++;
            }
        }

        $this->info("تم إرسال {$sent} تنبيهاً باقتراب انتهاء الاشتراك.");

        return self::SUCCESS;
    }
}
