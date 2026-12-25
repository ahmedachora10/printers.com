import { formatDateNumeric } from '@/lib/utils';
import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import { CalendarX } from 'lucide-react';

/**
 * Task 228: for all of the branch's users after the subscription ends — in the grace period, or
 * read-only mode after it.
 */
export function SubscriptionBanner() {
    const subscription = usePage<SharedData>().props.auth?.branch?.subscription;

    if (subscription?.state !== 'grace' && subscription?.state !== 'expired') {
        return null;
    }

    return (
        <div className="flex items-center justify-center gap-2 bg-red-600 px-4 py-2 text-center text-sm font-medium text-white">
            <CalendarX className="size-4 shrink-0" />
            <span>
                {subscription.state === 'grace'
                    ? `انتهى اشتراك الفرع — مهلة حتى ${formatDateNumeric(subscription.graceUntil!)}، تواصل مع الإدارة للتجديد`
                    : 'انتهى اشتراك الفرع — النظام في وضع القراءة فقط، تواصل مع الإدارة للتجديد'}
            </span>
        </div>
    );
}
