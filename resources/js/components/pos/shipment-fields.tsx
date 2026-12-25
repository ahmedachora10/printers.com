import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { formatCurrency } from '@/lib/utils';
import { type EditServiceInvoiceShipment, type PosCustomer, type PosCustomerAddress, type PosShippingProvider, type PosShippingZone } from '@/types/pos';
import { X } from 'lucide-react';

/**
 * Task 170 — a single delivery in the POS delivery card: its driver, address, zone and value. The
 * invoice carries as many as it likes, and its fee is their sum.
 */
export interface ShipmentDraft {
    /** The React key — stable for a new delivery that has no id yet. */
    key: string;
    /** The saved delivery's id; sent back on save so its driver's settlement stays linked to it. */
    id: number | null;
    providerId: number | null;
    zoneId: number | null;
    /** What management typed; empty = the zone's price. */
    fee: string;
    distanceKm: string;
    customerAddressId: number | null;
    address: string;
    addressLabel: string;
    locationUrl: string;
    /** A new address saved in the customer's book — added, not replacing. */
    saveAddress: boolean;
}

let draftSeq = 0;

/**
 * A new delivery, with the customer's default address already on it — so the cashier neither
 * guesses a distance nor searches for a district.
 */
export function newShipment(customer: PosCustomer | null): ShipmentDraft {
    return withCustomerAddress(
        {
            key: `new-${++draftSeq}`,
            id: null,
            providerId: null,
            zoneId: null,
            fee: '',
            distanceKm: '',
            customerAddressId: null,
            address: '',
            addressLabel: '',
            locationUrl: '',
            saveAddress: false,
        },
        customer?.addresses?.find((address) => address.isDefault) ?? null,
    );
}

export function savedShipment(saved: EditServiceInvoiceShipment, index = 0): ShipmentDraft {
    return {
        key: `saved-${saved.id ?? `q${index}`}`,
        id: saved.id,
        providerId: saved.providerId,
        zoneId: saved.zoneId,
        fee: saved.fee ? String(saved.fee) : '',
        distanceKm: saved.distanceKm != null ? String(saved.distanceKm) : '',
        customerAddressId: saved.customerAddressId,
        address: saved.address ?? '',
        addressLabel: '',
        locationUrl: '',
        saveAddress: false,
    };
}

/**
 * Choosing an address from the book (or none = a new address) fills its zone, and the typed value
 * is cleared.
 */
export function withCustomerAddress(draft: ShipmentDraft, address: PosCustomerAddress | null): ShipmentDraft {
    return {
        ...draft,
        customerAddressId: address?.id ?? null,
        address: address?.address ?? '',
        locationUrl: address?.locationUrl ?? '',
        addressLabel: '',
        saveAddress: false,
        ...(address?.deliveryZoneId != null ? { zoneId: address.deliveryZoneId, fee: '' } : {}),
    };
}

/**
 * The displayed value: what management typed if they did, otherwise the zone's price. An employee
 * does not type at all — the server ignores what they send and takes the zone's price.
 */
export function shipmentFee(draft: ShipmentDraft, zones: PosShippingZone[], canEditFee: boolean): number {
    const zonePrice = zones.find((zone) => zone.id === draft.zoneId)?.price ?? 0;

    return canEditFee && draft.fee !== '' ? Number(draft.fee) || 0 : zonePrice;
}

/** The delivery payload as StoreServiceInvoiceRequest reads it (`shipments.*`). */
export function shipmentPayload(draft: ShipmentDraft, canEditFee: boolean) {
    return {
        id: draft.id,
        provider_id: draft.providerId,
        zone_id: draft.zoneId,
        // The value is sent only by whoever may type it; for anyone else the server takes the
        // zone's price.
        fee: canEditFee && draft.fee !== '' ? Number(draft.fee) : null,
        distance_km: draft.distanceKm !== '' ? Number(draft.distanceKm) : null,
        customer_address_id: draft.customerAddressId,
        address: draft.address.trim() || null,
        save_address: draft.saveAddress,
        address_label: draft.addressLabel.trim() || null,
        location_url: draft.locationUrl.trim() || null,
    };
}

/**
 * Task 93 — the zone covering a typed distance.
 *
 * The range is half-open (`from <= d < to`), exactly like `DeliveryZone::coversDistance()` on the
 * server, so distance 5 belongs to zone 5–10 alone, not 0–5. Districts are never measured by
 * distance, so they are excluded from the search.
 */
function zoneForDistance(zones: PosShippingZone[], km: number): PosShippingZone | null {
    return (
        zones.find(
            (zone) =>
                zone.type === 'distance' &&
                zone.fromKm !== null &&
                km >= zone.fromKm &&
                (zone.toKm === null || km < zone.toKm),
        ) ?? null
    );
}

interface ShipmentFieldsProps {
    draft: ShipmentDraft;
    /** Its order in the card — for field ids and the server's error keys (`shipments.N.*`). */
    index: number;
    customer: PosCustomer | null;
    providers: PosShippingProvider[];
    zones: PosShippingZone[];
    canEditFee: boolean;
    errors: Record<string, string>;
    onChange: (next: ShipmentDraft) => void;
    onRemove: () => void;
}

export function ShipmentFields({ draft, index, customer, providers, zones, canEditFee, errors, onChange, onRemove }: ShipmentFieldsProps) {
    const id = (field: string) => `shipment-${index}-${field}`;
    const error = (field: string) => errors[`shipments.${index}.${field}`];
    const set = (patch: Partial<ShipmentDraft>) => onChange({ ...draft, ...patch });
    // Choosing a zone: its value is filled from its price, unless management typed a value.
    const applyZone = (zoneId: number | null) => set({ zoneId, fee: '' });

    /**
     * Typing the distance picks its zone by itself. The search is in distance zones only —
     * districts are not measured by distance, so typing a number does not displace a district the
     * cashier chose deliberately.
     */
    function applyDistance(value: string) {
        const km = Number(value);
        const match = value === '' || Number.isNaN(km) ? null : zoneForDistance(zones, km);
        set(match ? { distanceKm: value, zoneId: match.id, fee: '' } : { distanceKm: value });
    }

    return (
        <div className="space-y-3 rounded-md border p-3">
            <div className="flex items-end gap-2">
                <div className="min-w-0 flex-1 space-y-1">
                    <Label htmlFor={id('provider')} className="text-xs">
                        السائق أو شركة التوصيل
                    </Label>
                    <Select value={draft.providerId === null ? '' : String(draft.providerId)} onValueChange={(v) => set({ providerId: Number(v) })}>
                        <SelectTrigger id={id('provider')}>
                            <SelectValue placeholder="اختر السائق" />
                        </SelectTrigger>
                        <SelectContent>
                            {providers.map((provider) => (
                                <SelectItem key={provider.id} value={String(provider.id)}>
                                    {provider.name} — {provider.typeLabel}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>
                <Button type="button" variant="ghost" size="icon" className="size-11 shrink-0 md:size-9" onClick={onRemove} aria-label="حذف طلب التوصيل" title="حذف طلب التوصيل">
                    <X className="size-4" />
                </Button>
            </div>
            {error('provider_id') && <p className="text-destructive text-xs">{error('provider_id')}</p>}

            {draft.providerId !== null && (
                <>
                    {/* The customer's saved addresses: choosing one fills its zone and price, so no
                        distance is guessed and no district searched for. */}
                    {(customer?.addresses?.length ?? 0) > 0 && (
                        <div className="space-y-1">
                            <Label htmlFor={id('address-pick')} className="text-xs">
                                عنوان العميل
                            </Label>
                            <Select
                                value={draft.customerAddressId === null ? 'new' : String(draft.customerAddressId)}
                                onValueChange={(v) =>
                                    onChange(withCustomerAddress(draft, v === 'new' ? null : (customer?.addresses.find((a) => a.id === Number(v)) ?? null)))
                                }
                            >
                                <SelectTrigger id={id('address-pick')}>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {customer?.addresses.map((address) => (
                                        <SelectItem key={address.id} value={String(address.id)}>
                                            {address.displayLabel}
                                        </SelectItem>
                                    ))}
                                    <SelectItem value="new">عنوان جديد…</SelectItem>
                                </SelectContent>
                            </Select>
                            {error('customer_address_id') && <p className="text-destructive text-xs">{error('customer_address_id')}</p>}
                        </div>
                    )}

                    <div className="space-y-1">
                        <Label htmlFor={id('address')} className="text-xs">
                            العنوان
                        </Label>
                        <textarea
                            id={id('address')}
                            rows={2}
                            value={draft.address}
                            onChange={(e: React.ChangeEvent<HTMLTextAreaElement>) => set({ address: e.target.value })}
                            placeholder="الحي، الشارع، رقم المبنى"
                            className="border-input bg-background ring-offset-background placeholder:text-muted-foreground focus-visible:ring-ring flex min-h-[56px] w-full rounded-md border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none"
                        />
                        {error('address') && <p className="text-destructive text-xs">{error('address')}</p>}
                    </div>

                    {/* A new address for a customer who has a card is added to their book — an
                        addition, not a replacement of their existing address. */}
                    {customer && draft.customerAddressId === null && draft.address.trim() !== '' && (
                        <div className="space-y-2 rounded-md border border-dashed p-2">
                            <label className="flex cursor-pointer items-center gap-2 text-xs">
                                <Checkbox checked={draft.saveAddress} onCheckedChange={(checked) => set({ saveAddress: checked === true })} />
                                حفظ العنوان في بطاقة العميل
                            </label>
                            {draft.saveAddress && (
                                <Input
                                    value={draft.addressLabel}
                                    onChange={(e) => set({ addressLabel: e.target.value })}
                                    placeholder="اسم العنوان — المنزل، المكتب…"
                                    className="h-8 text-xs"
                                />
                            )}
                        </div>
                    )}

                    <div className="grid grid-cols-2 gap-2">
                        <div className="space-y-1">
                            <Label htmlFor={id('zone')} className="text-xs">
                                الحي أو الشريحة
                            </Label>
                            <Select value={draft.zoneId === null ? 'none' : String(draft.zoneId)} onValueChange={(v) => applyZone(v === 'none' ? null : Number(v))}>
                                <SelectTrigger id={id('zone')}>
                                    <SelectValue placeholder="اختر" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="none">بدون</SelectItem>
                                    {/* Districts first: the most common route in the POS. */}
                                    {zones.map((zone) => (
                                        <SelectItem key={zone.id} value={String(zone.id)}>
                                            {zone.name}
                                            {zone.rangeLabel ? ` (${zone.rangeLabel})` : ''} — {formatCurrency(zone.price)}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor={id('distance')} className="text-xs">
                                المسافة (كم)
                            </Label>
                            <Input
                                id={id('distance')}
                                type="number"
                                step="0.1"
                                min="0"
                                value={draft.distanceKm}
                                onChange={(e) => applyDistance(e.target.value)}
                                placeholder="اختياري"
                            />
                        </div>
                    </div>
                    {error('zone_id') && <p className="text-destructive text-xs">{error('zone_id')}</p>}

                    <div className="space-y-1">
                        <Label htmlFor={id('fee')} className="text-xs">
                            قيمة التوصيل
                        </Label>
                        <Input
                            id={id('fee')}
                            type="number"
                            step="0.01"
                            min="0"
                            value={canEditFee && draft.fee !== '' ? draft.fee : String(shipmentFee(draft, zones, canEditFee))}
                            onChange={(e) => set({ fee: e.target.value })}
                            disabled={!canEditFee}
                        />
                        <p className="text-muted-foreground text-xs">
                            {canEditFee ? 'تُملأ من الشريحة، وللإدارة تعديلها. شاملة الضريبة.' : 'تُحتسب من الشريحة المحددة — تعديلها للإدارة.'}
                        </p>
                        {error('fee') && <p className="text-destructive text-xs">{error('fee')}</p>}
                    </div>
                </>
            )}
        </div>
    );
}
