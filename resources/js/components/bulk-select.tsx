import { Checkbox } from '@/components/ui/checkbox';

type SetSelected = (update: (prev: number[]) => number[]) => void;

/** "All" for the bulk edit dialogs (employee and agent commissions — Tasks 277/278). */
export function SelectAllCheckbox({ ids, selected, setSelected }: { ids: number[]; selected: number[]; setSelected: SetSelected }) {
    return (
        <label className="flex items-center gap-1.5 text-sm">
            <Checkbox
                checked={ids.length > 0 && selected.length === ids.length}
                onCheckedChange={(c) => setSelected(() => (c === true ? ids : []))}
            />
            الكل
        </label>
    );
}

/** The row's name with its checkbox. */
export function SelectableName({ id, name, selected, setSelected }: { id: number; name: string; selected: number[]; setSelected: SetSelected }) {
    return (
        <label className="flex min-w-0 items-center gap-2 text-sm font-medium">
            <Checkbox
                checked={selected.includes(id)}
                onCheckedChange={(c) => setSelected((prev) => (c === true ? [...prev, id] : prev.filter((x) => x !== id)))}
            />
            <span className="truncate">{name}</span>
        </label>
    );
}
