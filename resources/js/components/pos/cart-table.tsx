import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { cn, formatCurrency } from '@/lib/utils';
import { ChevronDown, Copy, FileText, Minus, Plus, Trash2 } from 'lucide-react';
import { Fragment, useCallback, useEffect, useRef, useState, type ComponentProps, type ReactNode } from 'react';

export interface PosCartLineBase {
    key: string;
    name: string;
    unitPrice: number;
    qty: number;
    discountPct: number;
    isManual: boolean;
}

/**
 * The line price error: `text` is a short line read under the field, and `detail` is its full
 * explanation shown on hover (Task 81) — the text is shortened without losing its information.
 */
export interface PosPriceError {
    text: string;
    detail?: string;
}

interface PosCartTableProps<T extends PosCartLineBase> {
    lines: T[];
    /** header label for the first column, e.g. "Service" / "Product" */
    itemLabel: string;
    /** hint shown in the empty state */
    emptyHint: string;
    /** validation error rendered above the table */
    error?: string;
    /** show the picker dropdown instead of a static name (manual / unselected lines) */
    isLineSelectable: (line: T) => boolean;
    /** the service/product picker element for a selectable line */
    renderLineSelect: (line: T) => ReactNode;
    /** sub-text under the name, e.g. commission % or SKU */
    renderLineMeta: (line: T) => ReactNode;
    /** Task 281: a thumbnail before the name, opened in full on click — null without an image */
    getLineImage?: (line: T) => string | null;
    /** whether the unit price is editable (otherwise displayed read-only) */
    isPriceEditable: (line: T) => boolean;
    /**
     * An error message on the line's price — it colors the field and is written under it, and the
     * caller blocks saving because of it. Returns null when nothing is wrong (the common case).
     */
    getPriceError?: (line: T) => PosPriceError | null;
    /** A small hint below the price field — the measuring unit, for example: "SAR/m²". */
    getPriceHint?: (line: T) => string | null;
    /** max allowed discount % for the line */
    getMaxDiscount: (line: T) => number;
    getLineTotal: (line: T) => number;
    /**
     * The reverse direction of the line computation: the cashier types the agreed amount in the
     * total field, so the price is derived from it instead of the total being derived from the
     * price. The division is the caller's alone, as it is the one that knows the line's units —
     * pieces or meters — and whether a discount is taken off it. Without this function the column
     * stays read-only as before.
     */
    onTotalChange?: (line: T, total: number) => void;
    /** Which lines have an editable total — by default: those with an editable price. */
    isTotalEditable?: (line: T) => boolean;
    /**
     * Replaces the quantity stepper for a line whose quantity is derived rather than typed — like a
     * line of a product priced by the square meter, whose area comes from the dimensions inside the
     * line's details (Task 51).
     */
    renderQtyControl?: (line: T) => ReactNode;
    onQtyChange: (line: T, delta: number) => void;
    onPriceChange: (line: T, price: number) => void;
    onDiscountChange: (line: T, value: number) => void;
    onRemove: (key: string) => void;
    /** Task 286: repeats the line for another size — no button without it */
    onDuplicate?: (line: T) => void;
    onAddManual: () => void;
    /** optional collapsible detail panel rendered under a line (dimensions, commission owner …) */
    renderLineDetails?: (line: T) => ReactNode;
    /** compact chips describing the collapsed panel — shown on the toggle bar */
    renderLineSummary?: (line: T) => ReactNode;
    /** open a line's panel the first time it appears (e.g. a line still missing required input) */
    isLineDetailsInitiallyOpen?: (line: T) => boolean;
}

/**
 * The height of every control in the cart row — the stepper, the price field, the discount field
 * and the total. One for all of them so they stand on a single horizontal line (Task 61): without
 * this the stepper rises above its neighbouring fields by the height of its borders.
 */
const CONTROL_HEIGHT = 'h-11 md:h-8';

/**
 * The quantity can also be typed directly (Task 151): a draft while typing, and on blur or Enter it
 * is delivered as a difference from the current quantity — so the delta contract and the caller's
 * limits (the stock limit in the product POS) stay as they are. An invalid value goes back to the
 * previous one.
 */
function QuantityStepper({ qty, onChange }: { qty: number; onChange: (delta: number) => void }) {
    const [draft, setDraft] = useState<string | null>(null);

    const commit = () => {
        if (draft === null) return;
        const value = Number(draft);
        setDraft(null);
        if (Number.isInteger(value) && value >= 1 && value !== qty) onChange(value - qty);
    };

    return (
        <div className={cn('bg-background inline-flex items-center overflow-hidden rounded-md border', CONTROL_HEIGHT)}>
            <Button
                type="button"
                size="icon"
                variant="ghost"
                className="h-full w-11 rounded-none md:w-7"
                onClick={() => onChange(-1)}
                aria-label="إنقاص الكمية"
            >
                <Minus className="size-3" />
            </Button>
            <input
                type="text"
                inputMode="numeric"
                aria-label="الكمية"
                value={draft ?? qty}
                onChange={(e) => setDraft(e.target.value)}
                onFocus={(e) => e.target.select()}
                onBlur={commit}
                onKeyDown={(e) => {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        e.currentTarget.blur();
                    }
                }}
                className="focus:bg-accent/60 h-full w-10 bg-transparent text-center text-sm font-medium tabular-nums outline-none"
            />
            <Button
                type="button"
                size="icon"
                variant="ghost"
                className="h-full w-11 rounded-none md:w-7"
                onClick={() => onChange(1)}
                aria-label="زيادة الكمية"
            >
                <Plus className="size-3" />
            </Button>
        </div>
    );
}

const round2 = (n: number) => Math.round((n + Number.EPSILON) * 100) / 100;

/**
 * The total typed, not just displayed: it follows the computation unless the cashier is typing in
 * it now, and when they leave the field — or press Enter — its number is delivered to the caller to
 * derive the unit price from. The derivation is on blur, not on every keystroke, or the price would
 * jump with every half-typed number. The draft is cleared on delivery, so the field goes back to
 * following the computation, and the effect of rounding shows at once: 10 over a quantity of 3 has
 * a price of 3.33 and a total of 9.99.
 */
function EditableTotal({ total, onCommit }: { total: number; onCommit: (total: number) => void }) {
    const [draft, setDraft] = useState<string | null>(null);

    const commit = () => {
        if (draft === null) return;
        const value = round2(Number(draft));
        setDraft(null);
        if (draft.trim() === '' || !Number.isFinite(value) || value < 0 || value === round2(total)) return;
        onCommit(value);
    };

    return (
        <Input
            type="number"
            min={0}
            step="0.01"
            inputMode="decimal"
            aria-label="إجمالي السطر"
            value={draft ?? round2(total)}
            onChange={(e) => setDraft(e.target.value)}
            onBlur={commit}
            onKeyDown={(e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    e.currentTarget.blur();
                }
            }}
            className={cn(CONTROL_HEIGHT, 'text-center font-semibold')}
        />
    );
}

/**
 * Task 154 — a number field that can be cleared: zero is shown empty (placeholder "0"), and what is
 * typed stays text until leaving the field, so "0." or an empty value does not bounce back to zero
 * while typing. The value is sent live with every character, and empty = 0.
 */
export function DraftNumberInput({
    value,
    onValueChange,
    ...props
}: Omit<ComponentProps<typeof Input>, 'value' | 'onChange'> & { value: number; onValueChange: (value: number) => void }) {
    const [draft, setDraft] = useState<string | null>(null);

    return (
        <Input
            {...props}
            type="number"
            inputMode="decimal"
            placeholder="0"
            value={draft ?? (value || '')}
            onChange={(e) => {
                setDraft(e.target.value);
                onValueChange(Number(e.target.value) || 0);
            }}
            onBlur={() => setDraft(null)}
        />
    );
}

/**
 * A compact fact about a cart line, shown on the collapsed details bar so the
 * cashier can read a line's hidden settings without opening it.
 */
export function LineChip({ tone = 'neutral', children }: { tone?: 'neutral' | 'info' | 'warning'; children: ReactNode }) {
    return (
        <span
            className={cn(
                'inline-flex max-w-[16rem] items-center gap-1 truncate rounded-full border px-2 py-0.5 text-[11px] leading-4 font-medium',
                tone === 'neutral' && 'bg-background text-muted-foreground',
                tone === 'info' && 'border-sky-500/30 bg-sky-500/10 text-sky-700 dark:text-sky-400',
                tone === 'warning' && 'border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-400',
            )}
        >
            {children}
        </span>
    );
}

/** Field label + control pairing used inside a line's detail panel. */
export function LineField({ label, htmlFor, children }: { label: ReactNode; htmlFor?: string; children: ReactNode }) {
    return (
        <div className="space-y-1.5">
            <label htmlFor={htmlFor} className="text-muted-foreground block text-[11px] font-medium">
                {label}
            </label>
            {children}
        </div>
    );
}

/** Read-only computed figure, shaped like the inputs beside it so the row aligns. */
export function LineReadout({ children, tone = 'neutral' }: { children: ReactNode; tone?: 'neutral' | 'info' }) {
    return (
        <div
            className={cn(
                'flex h-9 items-center rounded-md border border-dashed px-3 text-sm font-semibold tabular-nums',
                tone === 'neutral' && 'bg-muted/50',
                tone === 'info' && 'border-sky-500/40 bg-sky-500/10 text-sky-700 dark:text-sky-400',
            )}
        >
            {children}
        </div>
    );
}

/**
 * The color of the helper texts inside the line details (Task 62). Clearly lighter than
 * `text-muted-foreground` because most of them are illustrative numbers — "area 1 m² × 5.00 = 5.00
 * per piece" — so in a dark color they read as one value among others rather than an explanation of
 * them. 75% keeps the contrast above 4.5:1 in light mode so the explanation does not become
 * unreadable.
 *
 * On the element itself, not on a parent wrapping it: opacity on the parent would also fade the
 * buttons and links inside it ("restore the service's price"), which are actions, not explanations.
 */
export const LINE_HINT_CLASS = 'text-muted-foreground/75';

/** Explanatory note under a control in a detail panel — deliberately faint. */
export function LineHint({ children, className }: { children: ReactNode; className?: string }) {
    return <p className={cn(LINE_HINT_CLASS, 'text-[11px]', className)}>{children}</p>;
}

/** Titled group inside a detail panel — keeps unrelated settings visibly apart. */
export function LineSection({ title, aside, children }: { title: ReactNode; aside?: ReactNode; children: ReactNode }) {
    return (
        <section className="space-y-2 p-3">
            <div className="flex items-center justify-between gap-2">
                <h4 className="text-xs font-semibold">{title}</h4>
                {aside && <span className={cn(LINE_HINT_CLASS, 'text-[11px]')}>{aside}</span>}
            </div>
            {children}
        </section>
    );
}

export function PosCartTable<T extends PosCartLineBase>({
    lines,
    itemLabel,
    emptyHint,
    error,
    isLineSelectable,
    renderLineSelect,
    renderLineMeta,
    getLineImage,
    isPriceEditable,
    getPriceError,
    getPriceHint,
    getMaxDiscount,
    getLineTotal,
    onTotalChange,
    isTotalEditable,
    renderQtyControl,
    onQtyChange,
    onPriceChange,
    onDiscountChange,
    onRemove,
    onDuplicate,
    onAddManual,
    renderLineDetails,
    renderLineSummary,
    isLineDetailsInitiallyOpen,
}: PosCartTableProps<T>) {
    // The table has six fixed columns — the commission owner moved to the list below (Task 56).
    const detailsColSpan = 6;

    // Panels stay closed so the cart reads as one list; the caller may ask for a
    // line to open on arrival (a sqm line still missing its dimensions), which is
    // applied once — after that the cashier's own toggling wins.
    const [openKeys, setOpenKeys] = useState<Set<string>>(new Set());
    const seenKeys = useRef(new Set<string>());
    const initiallyOpen = useRef(isLineDetailsInitiallyOpen);
    initiallyOpen.current = isLineDetailsInitiallyOpen;

    useEffect(() => {
        const toOpen = lines.filter((line) => !seenKeys.current.has(line.key) && initiallyOpen.current?.(line)).map((line) => line.key);
        lines.forEach((line) => seenKeys.current.add(line.key));
        if (toOpen.length > 0) {
            setOpenKeys((prev) => new Set([...prev, ...toOpen]));
        }
    }, [lines]);

    const toggleLine = useCallback((key: string) => {
        setOpenKeys((prev) => {
            const next = new Set(prev);
            if (!next.delete(key)) next.add(key);
            return next;
        });
    }, []);

    // Cell contents are shared by the desktop table and the stacked small-screen
    // cards, so a line renders identically in both.
    const nameControl = (line: T) =>
        isLineSelectable(line) ? (
            renderLineSelect(line)
        ) : (
            <div className="flex min-w-0 items-center gap-2">
                {getLineImage?.(line) && (
                    <a href={getLineImage(line)!} target="_blank" rel="noreferrer" title="تكبير الصورة">
                        <img src={getLineImage(line)!} alt="" className="size-9 shrink-0 rounded-full border object-cover" />
                    </a>
                )}
                <div className="min-w-0">
                    <p className="truncate text-sm font-medium">{line.name}</p>
                    <p className="text-muted-foreground text-xs">{renderLineMeta(line)}</p>
                </div>
                {onDuplicate && (
                    <Button
                        type="button"
                        size="icon"
                        variant="ghost"
                        className={cn('text-muted-foreground hover:text-primary w-11 shrink-0 md:w-7', CONTROL_HEIGHT)}
                        onClick={() => onDuplicate(line)}
                        title="تكرار البند"
                        aria-label={`تكرار ${line.name || itemLabel}`}
                    >
                        <Copy className="size-4" />
                    </Button>
                )}
            </div>
        );

    // The price hint and error are written **under** the field without shifting it: the three cells
    // are top-aligned (align-top), so the field itself stays on its neighbours' line however long
    // its tail is.
    const priceControl = (line: T) => {
        const priceError = getPriceError?.(line) ?? null;
        const priceHint = getPriceHint?.(line) ?? null;

        if (!isPriceEditable(line)) {
            return (
                <span className={cn('flex items-center text-sm tabular-nums md:justify-center', CONTROL_HEIGHT)}>
                    {formatCurrency(line.unitPrice)}
                </span>
            );
        }

        return (
            <div>
                <DraftNumberInput
                    min={0}
                    step="0.01"
                    value={line.unitPrice}
                    onValueChange={(value) => onPriceChange(line, Math.max(0, value))}
                    aria-invalid={priceError ? true : undefined}
                    className={cn(CONTROL_HEIGHT, 'text-center', priceError && 'border-destructive text-destructive focus-visible:ring-destructive')}
                />
                {priceHint && !priceError && <p className={cn(LINE_HINT_CLASS, 'mt-1 text-[10px] leading-tight')}>{priceHint}</p>}
                {priceError && (
                    <p className="text-destructive mt-1 text-[11px] leading-tight" title={priceError.detail}>
                        {priceError.text}
                    </p>
                )}
            </div>
        );
    };

    const qtyControl = (line: T) => renderQtyControl?.(line) ?? <QuantityStepper qty={line.qty} onChange={(delta) => onQtyChange(line, delta)} />;

    const discountControl = (line: T) => (
        <DraftNumberInput
            min={0}
            max={getMaxDiscount(line)}
            value={line.discountPct}
            onValueChange={(value) => onDiscountChange(line, value)}
            className={cn(CONTROL_HEIGHT, 'text-center')}
        />
    );

    // The total is editable where the price is — because editing it is editing the price by another
    // route — unless the caller narrows that further (a line without dimensions yet, so no units to
    // divide by).
    const totalControl = (line: T, className?: string) => {
        const total = getLineTotal(line);
        const editable = onTotalChange && (isTotalEditable ?? isPriceEditable)(line);

        if (!editable) {
            return (
                <span className={cn('flex items-center text-sm font-semibold tabular-nums', CONTROL_HEIGHT, className)}>{formatCurrency(total)}</span>
            );
        }

        return <EditableTotal total={total} onCommit={(value) => onTotalChange(line, value)} />;
    };

    const removeControl = (line: T) => (
        <Button
            type="button"
            size="icon"
            variant="ghost"
            className={cn('text-muted-foreground hover:text-destructive w-11 md:w-7', CONTROL_HEIGHT)}
            onClick={() => onRemove(line.key)}
            aria-label={`حذف ${line.name || itemLabel}`}
        >
            <Trash2 className="size-4" />
        </Button>
    );

    /** The toggle bar + panel shown under a line that has details to edit. */
    const detailsBlock = (line: T, details: ReactNode) => {
        const isOpen = openKeys.has(line.key);
        const summary = renderLineSummary?.(line);

        return (
            <div className="space-y-2">
                <button
                    type="button"
                    onClick={() => toggleLine(line.key)}
                    aria-expanded={isOpen}
                    className="hover:bg-accent/60 flex min-h-11 w-full items-center gap-2 rounded-md px-2 py-1.5 text-right transition md:min-h-0"
                >
                    <ChevronDown className={cn('text-muted-foreground size-3.5 shrink-0 transition-transform', isOpen && 'rotate-180')} />
                    <span className="flex min-w-0 flex-1 flex-wrap items-center gap-1.5">
                        {summary ?? <span className="text-muted-foreground text-[11px]">لا توجد تفاصيل مضافة</span>}
                    </span>
                    <span className="text-muted-foreground shrink-0 text-[11px]">{isOpen ? 'إخفاء' : 'تفاصيل'}</span>
                </button>

                {isOpen && <div className="bg-background divide-y rounded-lg border">{details}</div>}
            </div>
        );
    };

    return (
        <div className="space-y-3">
            {error && <p className="bg-destructive/10 text-destructive rounded-md p-2 text-sm">{error}</p>}

            {lines.length === 0 ? (
                <div className="text-muted-foreground flex flex-col items-center gap-3 py-16 text-center">
                    <FileText className="size-12 opacity-40" />
                    <p className="text-sm">{emptyHint}</p>
                    <Button type="button" variant="outline" size="sm" onClick={onAddManual}>
                        <Plus className="size-4" /> سطر يدوي
                    </Button>
                </div>
            ) : (
                <>
                    {/* Desktop — the full column grid */}
                    <div className="hidden overflow-hidden rounded-lg border md:block">
                        <Table>
                            <TableHeader>
                                {/* The headers are top-aligned, so their five labels stand on one
                                    line, and the "including VAT" hint hangs under "price" without
                                    shifting it. */}
                                <TableRow className="bg-muted/40 hover:bg-muted/40">
                                    <TableHead className="h-9 pt-2 text-right align-top">{itemLabel}</TableHead>
                                    <TableHead className="h-9 w-[8rem] pt-2 text-center align-top">الكمية</TableHead>
                                    {/* The prices entered include VAT — the hint is here because this is the field the employee types in. */}
                                    <TableHead className="h-9 w-[7rem] pt-2 text-center align-top leading-tight">
                                        السعر
                                        <span className="text-muted-foreground block text-[10px] font-normal">شامل الضريبة</span>
                                    </TableHead>
                                    <TableHead className="h-9 w-[6rem] pt-2 text-center align-top">خصم %</TableHead>
                                    <TableHead className="h-9 w-[7rem] pt-2 text-center align-top">الإجمالي</TableHead>
                                    <TableHead className="h-9 w-[3rem]" />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {lines.map((line) => {
                                    const details = renderLineDetails?.(line);

                                    return (
                                        <Fragment key={line.key}>
                                            {/* All the row's cells are top-aligned: the controls
                                                have one height (CONTROL_HEIGHT), so they stand on a
                                                single horizontal line, and a hint or error hanging
                                                under the price does not shift its neighbours (Task
                                                61). */}
                                            <TableRow className={cn(details && 'border-b-0 hover:bg-transparent')}>
                                                <TableCell className="p-2 align-top">{nameControl(line)}</TableCell>

                                                <TableCell className="p-2 text-center align-top">{qtyControl(line)}</TableCell>

                                                <TableCell className="p-2 text-center align-top">{priceControl(line)}</TableCell>

                                                <TableCell className="p-2 text-center align-top">{discountControl(line)}</TableCell>

                                                <TableCell className="p-2 text-center align-top">{totalControl(line, 'justify-center')}</TableCell>

                                                <TableCell className="p-2 text-center align-top">{removeControl(line)}</TableCell>
                                            </TableRow>

                                            {details && (
                                                <TableRow className="hover:bg-transparent">
                                                    <TableCell colSpan={detailsColSpan} className="px-2 pt-0 pb-2">
                                                        {detailsBlock(line, details)}
                                                    </TableCell>
                                                </TableRow>
                                            )}
                                        </Fragment>
                                    );
                                })}
                            </TableBody>
                        </Table>
                    </div>

                    {/* Small screens — one card per line, labelled instead of columned */}
                    <div className="space-y-3 md:hidden">
                        {lines.map((line) => {
                            const details = renderLineDetails?.(line);

                            return (
                                <div key={line.key} className="space-y-3 rounded-lg border p-3">
                                    <div className="flex items-start justify-between gap-2">
                                        <div className="min-w-0 flex-1">{nameControl(line)}</div>
                                        {removeControl(line)}
                                    </div>

                                    <div className="grid grid-cols-2 gap-3">
                                        <LineField label="الكمية">{qtyControl(line)}</LineField>
                                        <LineField label="السعر (شامل الضريبة)">{priceControl(line)}</LineField>
                                        <LineField label="خصم %">{discountControl(line)}</LineField>
                                        <LineField label="الإجمالي">{totalControl(line)}</LineField>
                                    </div>

                                    {details && detailsBlock(line, details)}
                                </div>
                            );
                        })}
                    </div>

                    <Button type="button" variant="outline" size="sm" className="h-11 w-full md:h-8" onClick={onAddManual}>
                        <Plus className="size-4" /> سطر يدوي
                    </Button>
                </>
            )}
        </div>
    );
}
