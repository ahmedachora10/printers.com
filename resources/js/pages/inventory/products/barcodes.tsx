import productRoutes from '@/actions/App/Http/Controllers/ProductController';
import { cn, formatCurrency } from '@/lib/utils';
import { Head, router } from '@inertiajs/react';
import JsBarcode from 'jsbarcode';
import { Printer, Trash2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

type Template = {
    name: string;
    width: number;
    height: number;
    /** label: one label per page (a thermal printer) — a4: a grid of labels on an A4 sheet */
    paper: 'label' | 'a4';
};

interface Props {
    products: { id: number; name: string; code: string; price: number }[];
    templates: Template[];
    /** Shared by every branch, so the managers' alone */
    canSaveTemplates: boolean;
}

/** The sizes the client named (17/12), and a custom one is saved as a template. */
const PRESETS: Template[] = [
    { name: '40×25 مم', width: 40, height: 25, paper: 'label' },
    { name: '50×30 مم', width: 50, height: 30, paper: 'label' },
    { name: '30×20 مم', width: 30, height: 20, paper: 'label' },
];

function Barcode({ value, height }: { value: string; height: number }) {
    const ref = useRef<SVGSVGElement>(null);
    useEffect(() => {
        if (ref.current) JsBarcode(ref.current, value, { format: 'CODE128', height, margin: 0, fontSize: 10, textMargin: 0 });
    }, [value, height]);

    return <svg ref={ref} className="h-auto max-w-full" />;
}

/**
 * Task 273: printing the selected products' barcodes — thermal or A4, with a number of copies per
 * product.
 */
export default function ProductBarcodes({ products, templates, canSaveTemplates }: Props) {
    const [t, setT] = useState<Template>(PRESETS[0]);
    const [copies, setCopies] = useState(1);
    const all = [...PRESETS, ...templates];
    const labels = products.flatMap((p) => Array.from({ length: copies }, () => p));
    const saveTemplates = (list: Template[]) => router.put(productRoutes.saveBarcodeTemplates.url(), { templates: list }, { preserveScroll: true });
    const field = 'rounded border px-2 py-1';

    return (
        <div dir="rtl" className="bg-white p-4 text-black">
            <Head title="طباعة الباركود" />
            <style>{`@page { size: ${t.paper === 'a4' ? 'A4' : `${t.width}mm ${t.height}mm`}; margin: ${t.paper === 'a4' ? '8mm' : '0'}; }`}</style>

            <div className="mb-4 flex flex-wrap items-end gap-3 text-sm print:hidden">
                <label className="space-y-1">
                    <span className="block text-xs text-neutral-500">القالب</span>
                    <select className={field} value={t.name} onChange={(e) => setT(all.find((x) => x.name === e.target.value) ?? PRESETS[0])}>
                        {all.map((x) => (
                            <option key={x.name}>{x.name}</option>
                        ))}
                    </select>
                </label>
                <label className="space-y-1">
                    <span className="block text-xs text-neutral-500">العرض × الارتفاع (مم)</span>
                    <span className="flex gap-1">
                        <input
                            type="number"
                            className={`${field} w-16`}
                            value={t.width}
                            onChange={(e) => setT({ ...t, name: 'مخصّص', width: +e.target.value })}
                        />
                        <input
                            type="number"
                            className={`${field} w-16`}
                            value={t.height}
                            onChange={(e) => setT({ ...t, name: 'مخصّص', height: +e.target.value })}
                        />
                    </span>
                </label>
                <label className="space-y-1">
                    <span className="block text-xs text-neutral-500">الورق</span>
                    <select
                        className={field}
                        value={t.paper}
                        onChange={(e) => setT({ ...t, name: 'مخصّص', paper: e.target.value as Template['paper'] })}
                    >
                        <option value="label">ملصقات حرارية</option>
                        <option value="a4">A4</option>
                    </select>
                </label>
                <label className="space-y-1">
                    <span className="block text-xs text-neutral-500">نسخ لكل منتج</span>
                    <input
                        type="number"
                        min={1}
                        className={`${field} w-16`}
                        value={copies}
                        onChange={(e) => setCopies(Math.max(1, +e.target.value))}
                    />
                </label>
                {canSaveTemplates && t.name === 'مخصّص' && (
                    <button
                        type="button"
                        className={field}
                        onClick={() => {
                            const name = window.prompt('اسم القالب')?.trim();
                            if (name) saveTemplates([...templates.filter((x) => x.name !== name), { ...t, name }]);
                        }}
                    >
                        حفظ كقالب
                    </button>
                )}
                {canSaveTemplates && templates.some((x) => x.name === t.name) && (
                    <button
                        type="button"
                        className={field}
                        title="حذف القالب"
                        onClick={() => (saveTemplates(templates.filter((x) => x.name !== t.name)), setT(PRESETS[0]))}
                    >
                        <Trash2 className="size-4" />
                    </button>
                )}
                <button
                    type="button"
                    onClick={() => window.print()}
                    className="flex items-center gap-2 rounded-md bg-neutral-900 px-3 py-1.5 text-white"
                >
                    <Printer className="size-4" /> طباعة
                </button>
            </div>

            <div className={t.paper === 'a4' ? 'flex flex-wrap gap-[2mm]' : ''}>
                {labels.map((p, i) => (
                    <div
                        key={i}
                        style={{ width: `${t.width}mm`, height: `${t.height}mm` }}
                        className={cn(
                            'flex flex-col items-center justify-center overflow-hidden border border-dashed border-neutral-300 p-[1mm] text-center leading-tight print:border-0',
                            t.paper === 'label' && 'break-after-page',
                        )}
                    >
                        <span className="w-full truncate text-[8pt] font-semibold">{p.name}</span>
                        <Barcode value={p.code} height={Math.max(10, t.height * 1.6)} />
                        <span className="text-[8pt]">{formatCurrency(p.price)}</span>
                    </div>
                ))}
            </div>
        </div>
    );
}
