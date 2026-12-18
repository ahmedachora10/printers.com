import inventory from '@/routes/inventory';
import { Link, usePage } from '@inertiajs/react';

export interface TransferSurplus {
    branch: string;
    qty: number;
}

/** تاسك 268: فائض البطاقة في فروع أخرى — يُقترح النقل الداخلي قبل الشراء. */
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
