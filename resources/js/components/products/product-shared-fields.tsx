import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { type ServicePricingType } from '@/types/branch-service';
import { type Option } from '@/types/product';

export interface SharedFieldsData {
    sku: string;
    barcode: string;
    name: string;
    category_id: string;
    unit_id: string;
    pricing_type: ServicePricingType;
    purchase_unit_id: string;
    purchase_unit_factor: string;
}

interface Props {
    data: SharedFieldsData;
    setData: (key: keyof SharedFieldsData, value: string) => void;
    errors: Partial<Record<keyof SharedFieldsData, string>>;
    categories: Option[];
    units: Option[];
    disabled?: boolean;
    /**
     * The variant: its name comes from its color and size, and it inherits the category, unit and
     * pricing type from its parent.
     */
    variant?: boolean;
}

/** The card data shared between branches — the product form and the master card dialog. */
export default function ProductSharedFields({ data, setData, errors, categories, units, disabled = false, variant = false }: Props) {
    const meter = data.pricing_type === 'linear' ? 'متر طولي' : 'متر مربع';
    const stockUnit = data.pricing_type === 'unit' ? (units.find((u) => u.id.toString() === data.unit_id)?.name ?? 'وحدة') : meter;

    return (
        <>
            <div className="grid grid-cols-2 gap-4">
                <div className="space-y-1">
                    <Label htmlFor="prod-sku">رمز SKU</Label>
                    <Input
                        id="prod-sku"
                        disabled={disabled}
                        value={data.sku}
                        onChange={(e) => setData('sku', e.target.value.toUpperCase())}
                        placeholder="تلقائي إذا تُرك فارغاً"
                        dir="ltr"
                        className="font-mono tracking-widest uppercase"
                    />
                    <InputError message={errors.sku} />
                </div>

                <div className="space-y-1">
                    <Label htmlFor="prod-barcode">الباركود</Label>
                    <Input
                        id="prod-barcode"
                        disabled={disabled}
                        value={data.barcode}
                        onChange={(e) => setData('barcode', e.target.value)}
                        placeholder="اختياري"
                        dir="ltr"
                        className="font-mono"
                    />
                    <InputError message={errors.barcode} />
                </div>
            </div>

            {!variant && (
                <>
                    <div className="space-y-1">
                        <Label htmlFor="prod-name">اسم المنتج</Label>
                        <Input
                            id="prod-name"
                            disabled={disabled}
                            value={data.name}
                            onChange={(e) => setData('name', e.target.value)}
                            placeholder="أدخل اسم المنتج"
                            autoFocus
                        />
                        <InputError message={errors.name} />
                    </div>

                    <div className="grid grid-cols-2 gap-4">
                        <div className="space-y-1">
                            <Label htmlFor="prod-category">الفئة</Label>
                            <Select disabled={disabled} value={data.category_id} onValueChange={(val) => setData('category_id', val)}>
                                <SelectTrigger id="prod-category">
                                    <SelectValue placeholder="اختر الفئة" />
                                </SelectTrigger>
                                <SelectContent>
                                    {categories.map((c) => (
                                        <SelectItem key={c.id} value={c.id.toString()}>
                                            {c.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.category_id} />
                        </div>

                        <div className="space-y-1">
                            <Label htmlFor="prod-unit">وحدة القياس</Label>
                            <Select disabled={disabled} value={data.unit_id} onValueChange={(val) => setData('unit_id', val)}>
                                <SelectTrigger id="prod-unit">
                                    <SelectValue placeholder="اختر الوحدة" />
                                </SelectTrigger>
                                <SelectContent>
                                    {units.map((u) => (
                                        <SelectItem key={u.id} value={u.id.toString()}>
                                            {u.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.unit_id} />
                        </div>
                    </div>

                    {/* Task 51: a product sold by the meter — the POS asks for its dimensions and
                        deducts meters (square or linear) from stock instead of pieces. */}
                    <div className="bg-muted/40 grid grid-cols-2 gap-4 rounded-lg border p-3">
                        <div className="space-y-1">
                            <Label htmlFor="prod-pricing-type">طريقة البيع</Label>
                            <Select disabled={disabled} value={data.pricing_type} onValueChange={(val) => setData('pricing_type', val)}>
                                <SelectTrigger id="prod-pricing-type">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="unit">بالقطعة</SelectItem>
                                    <SelectItem value="sqm">بالمتر المربع</SelectItem>
                                    <SelectItem value="linear">بالمتر الطولي</SelectItem>
                                </SelectContent>
                            </Select>
                            <InputError message={errors.pricing_type} />
                        </div>
                        <p className="text-muted-foreground self-end text-xs">
                            {data.pricing_type === 'unit'
                                ? 'الكمية تُباع وتُخصم من المخزون بالقطعة.'
                                : `سعر البيع والتكلفة يصيران لكل ${meter}، ونقطة البيع تطلب ${data.pricing_type === 'sqm' ? 'العرض والطول' : 'الطول'} وعدد القطع وتخصم الناتج من المخزون.`}
                        </p>
                    </div>

                    {/* A single purchase unit with a factor — a purchase order is written in it and enters stock in the product's unit. */}
                    <div className="grid grid-cols-2 gap-4">
                        <div className="space-y-1">
                            <Label htmlFor="prod-purchase-unit">وحدة الشراء (اختياري)</Label>
                            <Select
                                disabled={disabled}
                                value={data.purchase_unit_id || 'none'}
                                onValueChange={(val) => setData('purchase_unit_id', val === 'none' ? '' : val)}
                            >
                                <SelectTrigger id="prod-purchase-unit">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="none">نفس وحدة البيع</SelectItem>
                                    {units.map((u) => (
                                        <SelectItem key={u.id} value={u.id.toString()}>
                                            {u.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.purchase_unit_id} />
                        </div>
                        {data.purchase_unit_id && (
                            <div className="space-y-1">
                                <Label htmlFor="prod-purchase-factor">
                                    كم {stockUnit} في الـ{units.find((u) => u.id.toString() === data.purchase_unit_id)?.name}؟
                                </Label>
                                <Input
                                    id="prod-purchase-factor"
                                    disabled={disabled}
                                    type="number"
                                    min="0"
                                    step="0.0001"
                                    value={data.purchase_unit_factor}
                                    onChange={(e) => setData('purchase_unit_factor', e.target.value)}
                                    placeholder="12"
                                    dir="ltr"
                                />
                                <InputError message={errors.purchase_unit_factor} />
                            </div>
                        )}
                    </div>
                </>
            )}
        </>
    );
}
