import { Input } from '@/components/ui/input';

/**
 * An employee's commission on a service: a percentage or a fixed amount per unit (client answers —
 * question 5). Empty = no row = 0%.
 */
export interface RateValue {
    value: string;
    fixed: boolean;
}

export function rateFrom(pct: number | null | undefined, amount: number | null | undefined): RateValue {
    if (amount != null) return { value: String(amount), fixed: true };
    return { value: pct == null ? '' : String(pct), fixed: false };
}

export function ratePayload(rate: RateValue | undefined): { commission_pct: number | null; commission_amount: number | null } {
    const raw = rate?.value.trim() ?? '';
    if (raw === '') return { commission_pct: null, commission_amount: null };

    return rate!.fixed ? { commission_pct: null, commission_amount: Number(raw) } : { commission_pct: Number(raw), commission_amount: null };
}

interface Props {
    rate: RateValue;
    onChange: (next: RateValue) => void;
    disabled?: boolean;
    label: string;
}

export default function CommissionRateInput({ rate, onChange, disabled, label }: Props) {
    return (
        <div className="flex items-center gap-1.5">
            <Input
                type="number"
                min="0"
                max={rate.fixed ? undefined : 100}
                step="0.01"
                className="h-8 w-24 text-sm"
                value={rate.value}
                onChange={(e) => onChange({ ...rate, value: e.target.value })}
                placeholder="0"
                dir="ltr"
                disabled={disabled}
                aria-label={label}
            />
            <button
                type="button"
                className="text-muted-foreground hover:text-foreground w-12 rounded border px-1 py-1 text-xs disabled:opacity-50"
                onClick={() => onChange({ ...rate, fixed: !rate.fixed })}
                disabled={disabled}
                title={rate.fixed ? 'مبلغ ثابت للوحدة — اضغط للنسبة' : 'نسبة — اضغط لمبلغ ثابت'}
            >
                {rate.fixed ? 'ر.س' : '%'}
            </button>
        </div>
    );
}
