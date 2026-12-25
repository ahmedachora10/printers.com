import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import * as React from 'react';

/**
 * A single-number card at the top of a report: an icon, a title and a value, with an optional hint
 * below.
 *
 * It used to be defined locally in every report page with the same text; this is its single copy.
 */
export function SummaryCard({
    icon,
    label,
    value,
    valueClass,
    hint,
}: {
    icon: React.ReactNode;
    label: string;
    value: string;
    valueClass?: string;
    hint?: string;
}) {
    return (
        <Card className="min-w-0">
            <CardHeader className="pb-2">
                <CardTitle className="text-muted-foreground flex items-center gap-2 text-sm font-medium">
                    <span className="shrink-0">{icon}</span>
                    <span className="truncate">{label}</span>
                </CardTitle>
            </CardHeader>
            <CardContent>
                <p className={`truncate text-xl font-bold sm:text-2xl ${valueClass ?? ''}`}>{value}</p>
                {hint && <p className="text-muted-foreground mt-1 truncate text-sm tabular-nums">{hint}</p>}
            </CardContent>
        </Card>
    );
}
