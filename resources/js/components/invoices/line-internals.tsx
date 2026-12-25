import { formatCurrency } from '@/lib/utils';

/**
 * What the component needs from the line — accepted by the invoice screen and the review queue
 * alike.
 */
interface InternalCostLine {
    materialsCost: number | null;
    materialsTotal: number | null;
    commissionAmount: number | null;
    tierApplied: number | null;
}

/**
 * Task 94 — the line's internal figures: the material cost, the employee's commission on it, and
 * the tier applied. The server sends them null to whoever may not see them and to every printed
 * sheet, so nothing here hides anything — if the number arrived, its reader is entitled to see it.
 *
 * Drawn as muted lines under the item name along the lines of the commission owner line, not as new
 * columns: the table is shown as cards on mobile and cannot bear a sixth column.
 */
export default function LineInternals({ line }: { line: InternalCostLine }) {
    const hasMaterials = line.materialsTotal != null && line.materialsTotal > 0;
    const hasCommission = line.commissionAmount != null && line.commissionAmount > 0;

    if (!hasMaterials && !hasCommission && line.tierApplied == null) {
        return null;
    }

    return (
        <>
            {hasMaterials && (
                <span className="text-muted-foreground block text-xs">
                    الخامات: {formatCurrency(line.materialsCost ?? 0)} للوحدة — {formatCurrency(line.materialsTotal ?? 0)} للسطر
                </span>
            )}
            {hasCommission && (
                <span className="text-muted-foreground block text-xs">
                    عمولة الموظف عن السطر: {formatCurrency(line.commissionAmount ?? 0)}
                    {line.tierApplied != null && <> — الشريحة {line.tierApplied}</>}
                </span>
            )}
            {!hasCommission && line.tierApplied != null && (
                <span className="text-muted-foreground block text-xs">الشريحة المطبَّقة: {line.tierApplied}</span>
            )}
        </>
    );
}
