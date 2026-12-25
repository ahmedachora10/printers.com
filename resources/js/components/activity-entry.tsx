import { Badge } from '@/components/ui/badge';
import { cn } from '@/lib/utils';
import { type ActivityChange, type ActivityDetail, type ActivityEntry } from '@/types/activity';
import { Link } from '@inertiajs/react';
import { ShieldAlert } from 'lucide-react';

/**
 * Task 115: the row parts shared between the two activity log screens — the general table and a
 * single user's timeline. The sentence is built on the server (ActivityResource), and here is its
 * shape.
 */

const AVATAR_TONES = [
    'bg-blue-100 text-blue-700 dark:bg-blue-950 dark:text-blue-300',
    'bg-emerald-100 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300',
    'bg-amber-100 text-amber-700 dark:bg-amber-950 dark:text-amber-300',
    'bg-violet-100 text-violet-700 dark:bg-violet-950 dark:text-violet-300',
    'bg-rose-100 text-rose-700 dark:bg-rose-950 dark:text-rose-300',
    'bg-cyan-100 text-cyan-700 dark:bg-cyan-950 dark:text-cyan-300',
];

/** A fixed color per name — the sum of its letters, so the color does not jump between pages. */
function tone(name: string): string {
    let sum = 0;
    for (let i = 0; i < name.length; i++) sum += name.charCodeAt(i);
    return AVATAR_TONES[sum % AVATAR_TONES.length];
}

export function ActorAvatar({ name, className }: { name: string; className?: string }) {
    return (
        <span className={cn('flex size-7 shrink-0 items-center justify-center rounded-full text-xs font-bold', tone(name), className)} aria-hidden>
            {name.trim().charAt(0) || '؟'}
        </span>
    );
}

/**
 * "Someone edited a service invoice [SINV-RYD-12]" — the actor is optional on a single user's
 * screen.
 */
export function ActivitySentence({ entry, showCauser = true }: { entry: ActivityEntry; showCauser?: boolean }) {
    return (
        <span className="flex flex-wrap items-center gap-x-1.5 gap-y-1 text-sm">
            {showCauser && <span className="font-semibold">{entry.causerName}</span>}
            <span className="text-muted-foreground">{entry.action}</span>
            {entry.subjectType && <span className="text-muted-foreground">{entry.subjectType}</span>}
            {entry.subjectLabel &&
                (entry.subjectUrl ? (
                    <Link href={entry.subjectUrl} className="hover:no-underline">
                        <Badge variant="outline" className="hover:bg-muted font-mono text-xs" dir="ltr">
                            {entry.subjectLabel}
                        </Badge>
                    </Link>
                ) : (
                    <Badge variant="outline" className="font-mono text-xs" dir="ltr">
                        {entry.subjectLabel}
                    </Badge>
                ))}
        </span>
    );
}

/**
 * Long text (a note, a cancellation reason) is cut to two lines, with all of it in the browser
 * tooltip.
 */
function Value({ text, className }: { text: string; className?: string }) {
    return (
        <span className={cn('line-clamp-2 align-bottom', className)} title={text.length > 60 ? text : undefined}>
            {text}
        </span>
    );
}

/**
 * The differences box: the field, its old value ⇐ the new one, then the details that have no old
 * counterpart. Sensitive ones get an amber border — money, status and permission are read first.
 */
export function ActivityChanges({
    changes,
    details = [],
    sensitive = false,
    max = 6,
}: {
    changes: ActivityChange[];
    details?: ActivityDetail[];
    sensitive?: boolean;
    max?: number;
}) {
    if (changes.length === 0 && details.length === 0) return null;

    const shown = changes.slice(0, max);

    return (
        <div
            className={cn(
                'mt-2 space-y-1 rounded-lg border p-3',
                sensitive ? 'border-amber-300 bg-amber-50/60 dark:border-amber-900 dark:bg-amber-950/30' : 'bg-muted/40',
            )}
        >
            {shown.map((change) => (
                <p key={change.field} className="flex flex-wrap items-baseline gap-x-1 text-xs">
                    <span className="text-muted-foreground shrink-0">{change.label}:</span>
                    <Value text={change.old} className="text-muted-foreground line-through" />
                    <span className="text-muted-foreground shrink-0">⇐</span>
                    <Value text={change.new} className="font-medium" />
                </p>
            ))}
            {changes.length > shown.length && <p className="text-muted-foreground text-xs">وحقول أخرى ({changes.length - shown.length})</p>}
            {details.map((detail) => (
                <p key={detail.label} className="flex flex-wrap items-baseline gap-x-1 text-xs">
                    <span className="text-muted-foreground shrink-0">{detail.label}:</span>
                    <Value text={detail.value} className="font-medium" />
                </p>
            ))}
        </div>
    );
}

/** The "sensitive" badge on a row touching money, status or permission. */
export function SensitiveBadge({ sensitive }: { sensitive: boolean }) {
    if (!sensitive) return null;

    return (
        <Badge
            variant="outline"
            className="shrink-0 border-amber-300 bg-amber-50 text-xs font-normal text-amber-700 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-300"
        >
            <ShieldAlert className="size-3" />
            حسّاس
        </Badge>
    );
}

/** The section badge — sales, expenses, security… */
export function LogBadge({ label }: { label: string | null }) {
    if (!label) return null;

    return (
        <Badge variant="secondary" className="shrink-0 text-xs font-normal">
            {label}
        </Badge>
    );
}
