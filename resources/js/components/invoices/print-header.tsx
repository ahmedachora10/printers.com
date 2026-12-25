import { type InvoiceBranch } from '@/types/invoice';
import { type PosBranch } from '@/types/pos';
import { Link } from '@inertiajs/react';
import { Printer } from 'lucide-react';
import { useEffect } from 'react';
import { flushSync } from 'react-dom';

/** The minimum of branch data the header needs — covers a saved invoice and a POS invoice. */
export type PrintBranch = InvoiceBranch | PosBranch;

/**
 * The branch data under its name: the address, then the commercial register, then the tax number,
 * then the mobile number (Task 122), in this same order on every printed sheet (A4, thermal and
 * POS), so no two headers differ.
 *
 * The numbers are inside separate dir="ltr" elements so the units digit does not flip to the left,
 * and the Arabic label stays on the right.
 */
export function BranchIdentity({ branch, className = '' }: { branch: PrintBranch; className?: string }) {
    return (
        <div className={className}>
            {branch.address && <p>{branch.address}</p>}
            {branch.commercialRegNo && (
                <p>
                    السجل التجاري: <span dir="ltr">{branch.commercialRegNo}</span>
                </p>
            )}
            {branch.taxNumber && (
                <p>
                    الرقم الضريبي: <span dir="ltr">{branch.taxNumber}</span>
                </p>
            )}
            {branch.phone && (
                <p>
                    رقم الجوال : <span dir="ltr">{branch.phone}</span>
                </p>
            )}
        </div>
    );
}

/**
 * The thermal receipt's header: the logo centered at the top with a maximum height of 40px so it
 * does not swallow the 80mm width, then the branch name and its data. A branch without a logo makes
 * do with its name — no broken image and no reserved space.
 */
export function ThermalBranchHeader({ branch }: { branch: PrintBranch }) {
    const logoUrl = 'logoUrl' in branch ? branch.logoUrl : null;

    return (
        <>
            {logoUrl && <img src={logoUrl} alt="" className="mx-auto mb-1 h-10 w-auto object-contain" />}
            <h1 className="text-base font-bold">{branch.name ?? 'مركز الناسخ للطباعة'}</h1>
            <BranchIdentity branch={branch} className="text-xs" />
        </>
    );
}

/**
 * The "print" button above the sheet (not printed); it opens the print dialog automatically on load
 * — except with ?preview (Task 218: previewing a quotation). `back` is an optional back link on the
 * left.
 *
 * Task 291: with `onImagesChange` the sheet has product pictures, so nothing prints by itself — the
 * user picks one of two buttons, with the pictures or without.
 */
export function PrintToolbar({ back, onImagesChange }: { back?: { href: string; label: string }; onImagesChange?: (withImages: boolean) => void }) {
    const hasChoice = onImagesChange !== undefined;

    useEffect(() => {
        if (hasChoice || new URLSearchParams(window.location.search).has('preview')) return;
        const timer = setTimeout(() => window.print(), 400);
        return () => clearTimeout(timer);
    }, [hasChoice]);

    async function printSheet(withImages: boolean) {
        flushSync(() => onImagesChange?.(withImages));
        // A picture still loading would print blank; one that fails must not block the sheet.
        await Promise.allSettled([...document.images].map((image) => image.decode()));
        window.print();
    }

    return (
        <div className="mb-4 flex items-center justify-end gap-2 print:hidden">
            {back && (
                <Link href={back.href} className="me-auto rounded-md border px-3 py-1.5 text-sm">
                    {back.label}
                </Link>
            )}
            {hasChoice && (
                <button
                    type="button"
                    onClick={() => printSheet(true)}
                    className="bg-primary text-primary-foreground flex items-center gap-1 rounded-md px-3 py-1.5 text-sm"
                >
                    <Printer className="size-4" /> طباعة بالصور
                </button>
            )}
            <button
                type="button"
                onClick={() => printSheet(false)}
                className={
                    hasChoice
                        ? 'flex items-center gap-1 rounded-md border px-3 py-1.5 text-sm'
                        : 'bg-primary text-primary-foreground flex items-center gap-1 rounded-md px-3 py-1.5 text-sm'
                }
            >
                <Printer className="size-4" /> {hasChoice ? 'طباعة بدون صور' : 'طباعة'}
            </button>
        </div>
    );
}
