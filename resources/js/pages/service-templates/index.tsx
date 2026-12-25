import { destroy, duplicate as duplicateRoute, index, reorder } from '@/actions/App/Http/Controllers/ServiceTemplateController';
import { type AgentCommission, type BranchAgent } from '@/components/branch-services/branch-service-agents-modal';
import { type BranchEmployee, type EmployeeCommission } from '@/components/branch-services/branch-service-employees-modal';
import { DataTable, TablePagination, type ColumnDef } from '@/components/data-table';
import { FilterBar } from '@/components/filter-bar';
import BranchServiceManageModal from '@/components/service-templates/branch-service-manage-modal';
import ServiceTemplateFormModal from '@/components/service-templates/service-template-form-modal';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { type PaginatedServiceTemplate, type ServiceTemplate } from '@/types/service-template';
import { router } from '@inertiajs/react';
import { ArrowDown, ArrowUp, Copy, Network, Pencil, Plus, Trash2 } from 'lucide-react';
import { useCallback, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'قوالب الخدمات', href: '/service-templates' }];

interface BranchOption {
    id: number;
    name: string;
}

interface Props {
    templates: PaginatedServiceTemplate;
    branches: BranchOption[];
    branchEmployees: Record<number, BranchEmployee[]>;
    employeeCommissions: Record<number, EmployeeCommission[]>;
    branchAgents: Record<number, BranchAgent[]>;
    agentCommissions: Record<number, AgentCommission[]>;
    filters: {
        search?: string;
        status?: string;
    };
}

export default function ServiceTemplatesIndex({ templates, branches, branchEmployees, employeeCommissions, branchAgents, agentCommissions, filters }: Props) {
    const [formOpen, setFormOpen] = useState(false);
    const [editingTemplateId, setEditingTemplateId] = useState<number | null>(null);
    const editingTemplate = editingTemplateId ? (templates.data.find((t) => t.id === editingTemplateId) ?? null) : null;

    const [managingTemplateId, setManagingTemplateId] = useState<number | null>(null);
    const managingTemplate = managingTemplateId ? (templates.data.find((t) => t.id === managingTemplateId) ?? null) : null;

    const [deletingTemplateId, setDeletingTemplateId] = useState<number | null>(null);
    const deletingTemplate = deletingTemplateId ? (templates.data.find((t) => t.id === deletingTemplateId) ?? null) : null;

    function openCreate() {
        setEditingTemplateId(null);
        setFormOpen(true);
    }

    function openEdit(template: ServiceTemplate) {
        setEditingTemplateId(template.id);
        setFormOpen(true);
    }

    /**
     * Task 82: moving a row one step. The table is paginated by fifteen rows, so the visible page's
     * order is sent, and the server puts them in their places in the overall sequence — so the
     * order is global, not within the page, and its bounds are the page's first and last, not the
     * table's first.
     */
    const move = useCallback(
        (templateId: number, direction: -1 | 1) => {
            const ids = templates.data.map((t) => t.id);
            const from = ids.indexOf(templateId);
            const to = from + direction;
            if (from < 0 || to < 0 || to >= ids.length) return;

            [ids[from], ids[to]] = [ids[to], ids[from]];

            router.post(reorder.url(), { ids }, { preserveScroll: true, preserveState: true });
        },
        [templates.data],
    );

    /**
     * Task 83: a full copy with its branches' terms. It arrives inactive with a copy suffix on its
     * name, so its edit dialog opens at once for the user to name it before activating it — the
     * copy is a twin, not a new row filled from scratch, which is the point of the request: eight
     * lines that differ only in size.
     */
    const duplicateTemplate = useCallback((template: ServiceTemplate) => {
        router.post(
            duplicateRoute.url({ serviceTemplate: template.id }),
            {},
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: (page) => {
                    const list = (page.props.templates as PaginatedServiceTemplate).data;
                    // The copy is the latest row carrying the original's name and its suffix — it
                    // may fall outside the page if the ordering splits it, and then nothing opens.
                    const copy = list
                        .filter((t) => t.id !== template.id && t.name.startsWith(`${template.name} — نسخة`))
                        .sort((a, b) => b.id - a.id)[0];

                    if (copy) {
                        setEditingTemplateId(copy.id);
                        setFormOpen(true);
                    }
                },
            },
        );
    }, []);

    function handleDelete() {
        if (!deletingTemplateId) return;
        router.delete(destroy.url({ id: deletingTemplateId }), {
            preserveScroll: true,
            onError: (errors) => toast.error(Object.values(errors)[0] ?? 'تعذّر حذف القالب'),
            onFinish: () => setDeletingTemplateId(null),
        });
    }

    const columns = useMemo<ColumnDef<ServiceTemplate>[]>(
        () => [
            {
                key: 'order',
                header: 'الترتيب',
                headerClassName: 'w-24',
                cell: (template) => {
                    const position = templates.data.indexOf(template);

                    return (
                        <div className="flex items-center gap-1">
                            <Button
                                variant="outline"
                                size="sm"
                                title="تحريك لأعلى"
                                disabled={position <= 0}
                                onClick={() => move(template.id, -1)}
                            >
                                <ArrowUp className="h-3.5 w-3.5" />
                            </Button>
                            <Button
                                variant="outline"
                                size="sm"
                                title="تحريك لأسفل"
                                disabled={position < 0 || position >= templates.data.length - 1}
                                onClick={() => move(template.id, 1)}
                            >
                                <ArrowDown className="h-3.5 w-3.5" />
                            </Button>
                        </div>
                    );
                },
            },
            {
                key: 'name',
                header: 'اسم الخدمة',
                sortable: true,
                cell: (template) => (
                    <div>
                        <p className="font-medium">
                            {template.name}
                            {/* A service a branch manager created for their branch alone (Task 45) */}
                            {template.ownerBranchName && (
                                <span className="text-muted-foreground me-2 text-xs font-normal">— خاصة بـ {template.ownerBranchName}</span>
                            )}
                        </p>
                        {template.description && <p className="text-muted-foreground line-clamp-1 text-xs">{template.description}</p>}
                    </div>
                ),
            },
            {
                key: 'branches',
                header: 'الفروع',
                cell: (template) => <span className="text-muted-foreground text-sm">{template.branches?.length ?? 0} فرع</span>,
            },
            {
                key: 'isActive',
                header: 'الحالة',
                cell: (template) =>
                    template.isActive ? (
                        <Badge variant="outline" className="gap-1.5 border-green-200 bg-green-50 text-green-700">
                            <span className="inline-block size-1.5 rounded-full bg-green-500" />
                            نشط
                        </Badge>
                    ) : (
                        <Badge variant="outline" className="border-border bg-muted/60 text-muted-foreground gap-1.5">
                            <span className="bg-muted-foreground/50 inline-block size-1.5 rounded-full" />
                            غير نشط
                        </Badge>
                    ),
            },
            {
                key: 'actions',
                header: '',
                headerClassName: 'w-44',
                cell: (template) => (
                    <div className="flex items-center gap-1.5">
                        <Button variant="outline" size="sm" title="إدارة الفروع" onClick={() => setManagingTemplateId(template.id)}>
                            <Network className="h-3.5 w-3.5" />
                        </Button>
                        <Button variant="outline" size="sm" title="تعديل" onClick={() => openEdit(template)}>
                            <Pencil className="h-3.5 w-3.5" />
                        </Button>
                        <Button
                            variant="outline"
                            size="sm"
                            title="تكرار بنفس الأسعار والمواصفات"
                            onClick={() => duplicateTemplate(template)}
                        >
                            <Copy className="h-3.5 w-3.5" />
                        </Button>
                        <Button
                            variant="outline"
                            size="sm"
                            title="حذف"
                            className="text-destructive hover:text-destructive"
                            onClick={() => setDeletingTemplateId(template.id)}
                        >
                            <Trash2 className="h-3.5 w-3.5" />
                        </Button>
                    </div>
                ),
            },
        ],
        [templates.data, move, duplicateTemplate],
    );

    const [search, setSearch] = useState(filters.search ?? '');
    const [filterValues, setFilterValues] = useState<Record<string, string>>({
        status: filters.status ?? '',
    });
    const searchTimeout = useRef<ReturnType<typeof setTimeout>>(null);

    const handleSearchChange = (value: string) => {
        setSearch(value);
        if (searchTimeout.current) clearTimeout(searchTimeout.current);
        searchTimeout.current = setTimeout(() => {
            router.get(
                index.url(),
                {
                    ...(value && { search: value }),
                    ...(filterValues.status && { status: filterValues.status }),
                },
                { preserveState: true, replace: true },
            );
        }, 400);
    };

    const handleFilterChange = (key: string, val: string) => {
        const next = { ...filterValues, [key]: val };
        setFilterValues(next);
        router.get(index.url(), { ...(search && { search }), ...(next.status && { status: next.status }) }, { preserveState: true, replace: true });
    };

    const handleClearAll = () => {
        setSearch('');
        setFilterValues({ status: '' });
        if (searchTimeout.current) clearTimeout(searchTimeout.current);
        router.get(index.url(), {}, { preserveState: true, replace: true });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="p-6">
                <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold">إدارة قوالب الخدمات</h1>
                        {/* Task 82: the order is global across pages, so the arrow on the last row moves it to the next page. */}
                        <p className="text-muted-foreground mt-1 text-xs">
                            الترتيب يسري على نقطة البيع وخدمات الفرع، وهو ترتيب عامّ عبر كل الصفحات لا داخل الصفحة وحدها.
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Button size="sm" onClick={openCreate}>
                            <Plus className="size-4" /> إضافة قالب
                        </Button>
                    </div>
                </div>

                <div className="mb-6">
                    <FilterBar
                        searchable
                        searchPlaceholder="بحث في قوالب الخدمات..."
                        searchValue={search}
                        onSearchChange={handleSearchChange}
                        filters={[
                            {
                                key: 'status',
                                placeholder: 'الحالة',
                                options: [
                                    { value: '1', label: 'نشط' },
                                    { value: '0', label: 'غير نشط' },
                                ],
                            },
                        ]}
                        filterValues={filterValues}
                        onFilterChange={handleFilterChange}
                        onClearAll={handleClearAll}
                    />
                </div>

                <DataTable rowOffset={Number(templates.meta.from ?? 1) - 1} columns={columns} data={templates.data} keyExtractor={(t) => t.id} />

                <TablePagination
                    currentPage={templates.meta.current_page as number}
                    totalPages={templates.meta.last_page as number}
                    totalItems={templates.meta.total as number}
                    from={templates.meta.from as number}
                    to={templates.meta.to as number}
                    onPageChange={(page) => {
                        router.reload({ data: { page } });
                    }}
                />
            </div>

            {/* Delete confirmation dialog */}
            <Dialog open={!!deletingTemplateId} onOpenChange={(open) => !open && setDeletingTemplateId(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>تأكيد الحذف</DialogTitle>
                        <DialogDescription>
                            هل أنت متأكد من حذف قالب "{deletingTemplate?.name}"؟ سيُحذف من كل الفروع المرتبطة به، ولا يمكن حذفه إذا كان مستخدماً في فواتير.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeletingTemplateId(null)}>
                            إلغاء
                        </Button>
                        <Button variant="destructive" onClick={handleDelete}>
                            حذف
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Create / Edit modal */}
            <ServiceTemplateFormModal
                key={editingTemplateId ?? 'create'}
                open={formOpen}
                onOpenChange={(open) => {
                    setFormOpen(open);
                    if (!open) setEditingTemplateId(null);
                }}
                template={editingTemplate ?? undefined}
            />

            {/* Manage branch services modal */}
            <BranchServiceManageModal
                key={managingTemplateId ?? 'manage'}
                open={!!managingTemplateId}
                onOpenChange={(open) => {
                    if (!open) setManagingTemplateId(null);
                }}
                template={managingTemplate}
                branches={branches}
                branchEmployees={branchEmployees}
                employeeCommissions={employeeCommissions}
                branchAgents={branchAgents}
                agentCommissions={agentCommissions}
            />
        </AppLayout>
    );
}
