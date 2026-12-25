import inventory from '@/routes/inventory';
import { Link, usePage } from '@inertiajs/react';

export interface TransferSurplus {
    branch: string;
    qty: number;
}

/** Task 268: the card's surplus in other branches — an internal transfer is suggested before buying. */
export default function TransferSurplusHint({ surplus, masterId }: { surplus?: TransferSurplus[]; masterId?: number | null }) {
    const { canRequestTransfer } = usePage<{ canRequestTransfer?: boolean }>().props;

    if (!surplus?.length) return null;

    return (
        <p className="text-xs text-amber-700 dark:text-amber-400">
            متوفر فائض {surplus.map((s) => `${s.qty.toLocaleString('ar-SA')} في ${s.branch}`).join('، ')}
            {canRequestTransfer && masterId && (
                <>
                    {' — '}
                    <Link className="font-medium underline" href={inventory.stockTransfers.index({ query: { request_master: masterId } }).url}>
                        اطلب نقلاً
                    </Link>
                </>
            )}
        </p>
    );
}
