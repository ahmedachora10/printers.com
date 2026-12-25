import { Button } from '@/components/ui/button';
import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import { Download } from 'lucide-react';

/**
 * The "export to Excel" button shared between the report pages. The auditor (Task 125) views the
 * report and does not export it — the export routes are outside their group anyway — so it is not
 * shown to them.
 */
export function ReportExportButton({ href, disabled }: { href: string; disabled?: boolean }) {
    if (usePage<SharedData>().props.auth.role === 'auditor') {
        return null;
    }

    return (
        <Button asChild variant="outline" disabled={disabled}>
            <a href={href}>
                <Download className="size-4" /> تصدير Excel
            </a>
        </Button>
    );
}
