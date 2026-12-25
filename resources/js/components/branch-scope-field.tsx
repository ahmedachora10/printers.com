import InputError from '@/components/input-error';
import { FilterMultiSelect } from '@/components/reports/filter-fields';

/** The branches of a branch-owned record (Task 238): empty = general for every branch. */
export interface BranchScoped {
    branches?: { id: number; name: string }[];
}

/** The branches as FilterMultiSelect reads them: "3,7", and empty = general. */
export const scopeValue = (record?: BranchScoped | null) => (record?.branches ?? []).map((b) => b.id).join(',');

/** "General" or the branch names. */
export const scopeLabel = (record: BranchScoped) => (record.branches?.length ? record.branches.map((b) => b.name).join('، ') : 'عامة');

/**
 * The field's value as branch_ids[] for the server; without a branch list (a branch manager) it is
 * not sent — the server pins it to their branch.
 */
export const scopeIds = (value: string, branches?: unknown[] | null) => (branches ? (value ? value.split(',') : []) : undefined);

/** "Scope" for the super admin: one branch or several, and none = general. */
export function BranchScopeField({
    value,
    onChange,
    branches,
    error,
}: {
    value: string;
    onChange: (value: string) => void;
    branches: { id: number; name: string }[];
    error?: string;
}) {
    return (
        <div className="space-y-1">
            <FilterMultiSelect
                label="النطاق"
                value={value}
                onChange={onChange}
                options={branches.map((b) => ({ value: b.id.toString(), label: b.name }))}
                allLabel="عامة (كل الفروع)"
                searchPlaceholder="ابحث عن فرع..."
            />
            <InputError message={error} />
        </div>
    );
}
