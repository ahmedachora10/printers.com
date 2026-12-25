import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { ChevronDown, ChevronUp, Columns3 } from 'lucide-react';
import type { ReactNode } from 'react';

/** Task 275: the full order and the hidden ones — saved on the user. */
export interface ColumnPrefs {
    order: string[];
    hidden: string[];
}

/**
 * The ordered ones first in their order, and those not ordered (a new column or the actions) after
 * them in their original order.
 */
export function arrangeColumns<T extends { key: string }>(columns: T[], prefs: ColumnPrefs): T[] {
    const rank = (key: string) => (prefs.order.includes(key) ? prefs.order.indexOf(key) : prefs.order.length);

    return [...columns].sort((a, b) => rank(a.key) - rank(b.key));
}

/** Showing, hiding and ordering columns — only those with a text heading (not the actions column). */
export default function ColumnsMenu({
    columns,
    prefs,
    onChange,
}: {
    columns: { key: string; header: ReactNode }[];
    prefs: ColumnPrefs;
    onChange: (prefs: ColumnPrefs) => void;
}) {
    const list = arrangeColumns(columns, prefs).filter((c) => typeof c.header === 'string' && c.header);
    const move = (i: number, by: number) => {
        const keys = list.map((c) => c.key);
        [keys[i], keys[i + by]] = [keys[i + by], keys[i]];
        onChange({ ...prefs, order: keys });
    };

    return (
        <Popover>
            <PopoverTrigger asChild>
                <Button size="sm" variant="outline">
                    <Columns3 className="size-4" /> الأعمدة
                </Button>
            </PopoverTrigger>
            <PopoverContent align="end" className="w-64 space-y-1 p-2">
                {list.map((c, i) => (
                    <div key={c.key} className="flex items-center gap-2 text-sm">
                        <Checkbox
                            checked={!prefs.hidden.includes(c.key)}
                            onCheckedChange={(on) =>
                                onChange({ ...prefs, hidden: on ? prefs.hidden.filter((k) => k !== c.key) : [...prefs.hidden, c.key] })
                            }
                        />
                        <span className="flex-1">{c.header}</span>
                        <Button size="icon" variant="ghost" className="size-6" title="تقديم" disabled={i === 0} onClick={() => move(i, -1)}>
                            <ChevronUp className="size-4" />
                        </Button>
                        <Button
                            size="icon"
                            variant="ghost"
                            className="size-6"
                            title="تأخير"
                            disabled={i === list.length - 1}
                            onClick={() => move(i, 1)}
                        >
                            <ChevronDown className="size-4" />
                        </Button>
                    </div>
                ))}
            </PopoverContent>
        </Popover>
    );
}
