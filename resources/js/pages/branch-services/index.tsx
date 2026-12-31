import branchServiceRoutes, { destroy } from '@/actions/App/Http/Controllers/BranchServiceController';
import BranchServiceAgentsModal, { type AgentCommission, type BranchAgent } from '@/components/branch-services/branch-service-agents-modal';
import BranchServiceEmployeesModal, {
    type BranchEmployee,
    type EmployeeCommission,
} from '@/components/branch-services/branch-service-employees-modal';
import BranchServiceFormModal from '@/components/branch-services/branch-service-form-modal';
import BranchServiceMaterialsModal from '@/components/branch-services/branch-service-materials-modal';
import BranchServicesBulkEditDialog from '@/components/branch-services/branch-services-bulk-edit-dialog';
import ConvertToProductsDialog from '@/components/branch-services/convert-to-products-dialog';
import { DataTable, TablePagination, type ColumnDef } from '@/components/data-table';
import { FilterBar } from '@/components/filter-bar';
import ImportDialog from '@/components/import/import-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AppLayout from '@/layouts/app-layout';
import { isMeasured, unitSuffix } from '@/lib/service-pricing';
import { formatCurrency } from '@/lib/utils';
import branchServicesRoute from '@/routes/branch-services';
import { type BreadcrumbItem } from '@/types';
import { type BranchProductOption, type BranchService } from '@/types/branch-service';
import { router } from '@inertiajs/react';
import { Boxes, Download, Package, Pencil, Plus, Trash2, Upload, UserRoundCheck, Users } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'خدمات الفرع', href: '/branch-services' }];

interface ServiceTemplateOption {
    id: number;
    name: string;
}

interface BranchOption {
    id: number;
    name: string;
}

interface PaginatedBranchService {
    data: BranchService[];
    links: unknown;
    meta: Record<string, unknown>;
}

interface Props {
    branchServices: PaginatedBranchService;
    serviceTemplates: ServiceTemplateOption[];
    /** The branch's products available for linking to a service as a stock material (Task 50) */
    products: BranchProductOption[];
    userBranch: BranchOption | null;
    employees: BranchEmployee[];
    employeeCommissions: Record<number, EmployeeCommission[]>;
    agents: BranchAgent[];
    agentCommissions: Record<number, AgentCommission[]>;
    /** "Convert to products": the new product's category and unit */
    productCategories: { id: number; name: string }[];
    productUnits: { id: number; name: string }[];
    filters: { search?: string; status?: string };
}

export default function BranchServicesIndex({
    branchServices,
    serviceTemplates,
    products,
    userBranch,
    employees,
    employeeCommissions,
    agents,
    agentCommissions,
    productCategories,
    productUnits,
    filters,
}: Props) {
    const [selectedIds, setSelectedIds] = useState<number[]>([]);
    const selected = branchServices.data.filter((s) => selectedIds.includes(s.id));
    const [convertOpen, setConvertOpen] = useState(false);
    const [bulkOpen, setBulkOpen] = useState(false);
    const [tableKey, setTableKey] = useState(0);
    // A new page, a search or a completed conversion: the rows change and the table is rebuilt, so
    // the selection is emptied. A status toggle keeps the same rows, and so the selection.
    const rowsKey = branchServices.data.map((s) => s.id).join();
    useEffect(() => setSelectedIds([]), [rowsKey]);

    const [formOpen, setFormOpen] = useState(false);
    const [importOpen, setImportOpen] = useState(false);
    const [editingServiceId, setEditingServiceId] = useState<number | null>(null);
    const editingService = editingServiceId ? (branchServices.data.find((s) => s.id === editingServiceId) ?? null) : null;

    const [employeesServiceId, setEmployeesServiceId] = useState<number | null>(null);
    const employeesService = employeesServiceId ? (branchServices.data.find((s) => s.id === employeesServiceId) ?? null) : null;

    const [agentsServiceId, setAgentsServiceId] = useState<number | null>(null);
    const agentsService = agentsServiceId ? (branchServices.data.find((s) => s.id === agentsServiceId) ?? null) : null;

    const [materialsServiceId, setMaterialsServiceId] = useState<number | null>(null);
    const materialsService = materialsServiceId ? (branchServices.data.find((s) => s.id === materialsServiceId) ?? null) : null;

    const [deletingServiceId, setDeletingServiceId] = useState<number | null>(null);
    const deletingService = deletingServiceId ? (branchServices.data.find((s) => s.id === deletingServiceId) ?? null) : null;

    function openCreate() {
        setEditingServiceId(null);
        setFormOpen(true);
    }

    function openEdit(service: BranchService) {
        setEditingServiceId(service.id);
        setFormOpen(true);
    }

    function handleDelete() {
        if (!deletingServiceId) return;
        router.delete(destroy.url({ id: deletingServiceId }), {
            onFinish: () => setDeletingServiceId(null),
        });
    }

    const columns = useMemo<ColumnDef<BranchService>[]>(
        () => [
            {
                key: 'serviceTemplateName',
                header: 'الخدمة',
                sortable: true,
                cell: (s) => <span className="font-medium">{s.serviceTemplateName ?? '—'}</span>,
            },
            {
                key: 'branchName',
                header: 'الفرع',
                cell: (s) => <span className="text-muted-foreground">{s.branchName}</span>,
            },
            {
                key: 'baseCommissionPct',
                header: 'نسبة العمولة',
                cell: (s) => <span className="text-primary font-medium">{s.baseCommissionPct}%</span>,
            },
            {
                key: 'maxDiscountPct',
                header: 'أقصى خصم',
                cell: (s) => <span>{s.maxDiscountPct}%</span>,
            },
            {
                key: 'maxSellingPrice',
                header: 'أعلى سعر',
                cell: (s) =>
                    s.maxSellingPrice !== null && s.maxSellingPrice > 0 ? (
                        <span className="tabular-nums">
                            {formatCurrency(s.maxSellingPrice)}
                            {isMeasured(s.pricingType) && <span className="text-muted-foreground text-xs"> /{unitSuffix(s.pricingType)}</span>}
                        </span>
                    ) : (
                        <span className="text-muted-foreground text-sm">مفتوح</span>
                    ),
            },
            {
                key: 'minSellingPrice',
                header: 'أقل سعر',
                cell: (s) =>
                    s.minSellingPrice !== null && s.minSellingPrice > 0 ? (
                        <span className="tabular-nums">
                            {formatCurrency(s.minSellingPrice)}
                            {isMeasured(s.pricingType) && <span className="text-muted-foreground text-xs"> /{unitSuffix(s.pricingType)}</span>}
                        </span>
                    ) : (
                        <span className="text-muted-foreground text-sm">مفتوح</span>
                    ),
            },
            {
                key: 'isActive',
                header: 'الحالة',
                // Task 116: the template is an upper breaker — a service the super admin disabled
                // does not sell in any branch whatever the row's status, and the screen says why.
                cell: (s) =>
                    !s.templateIsActive ? (
                        <Badge
                            variant="outline"
                            className="gap-1.5 border-amber-200 bg-amber-50 text-amber-700 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-300"
                        >
                            <span className="inline-block size-1.5 rounded-full bg-amber-500" />
                            معطَّلة من الإدارة
                        </Badge>
                    ) : (
                        <button
                            type="button"
                            title={s.isActive ? 'اضغط للإيقاف' : 'اضغط للتفعيل'}
                            className="cursor-pointer"
                            onClick={() => router.patch(branchServiceRoutes.toggleStatus.url(s.id), {}, { preserveScroll: true })}
                        >
                            {s.isActive ? (
                                <Badge variant="outline" className="gap-1.5 border-green-200 bg-green-50 text-green-700">
                                    <span className="inline-block size-1.5 rounded-full bg-green-500" />
                                    نشطة
                                </Badge>
                            ) : (
                                <Badge variant="outline" className="border-border bg-muted/60 text-muted-foreground gap-1.5">
                                    <span className="bg-muted-foreground/50 inline-block size-1.5 rounded-full" />
                                    غير نشطة
                                </Badge>
                            )}
                        </button>
                    ),
            },
            {
                key: 'actions',
                header: '',
                headerClassName: 'w-36',
                cell: (s) => (
                    <div className="flex items-center gap-1.5">
                        <Button
                            variant="outline"
                            size="sm"
                            title={s.materials.length > 0 ? `خامات المخزون (${s.materials.length})` : 'خامات المخزون'}
                            onClick={() => setMaterialsServiceId(s.id)}
                        >
                            <Package className="h-3.5 w-3.5" />
                            {s.materials.length > 0 && <span className="text-[11px] tabular-nums">{s.materials.length}</span>}
                        </Button>
                        <Button variant="outline" size="sm" title="عمولات الموظفين" onClick={() => setEmployeesServiceId(s.id)}>
                            <Users className="h-3.5 w-3.5" />
                        </Button>
                        <Button variant="outline" size="sm" title="عمولات المناديب" onClick={() => setAgentsServiceId(s.id)}>
                            <UserRoundCheck className="h-3.5 w-3.5" />
                        </Button>
                        <Button variant="outline" size="sm" title="تعديل" onClick={() => openEdit(s)}>
                            <Pencil className="h-3.5 w-3.5" />
                        </Button>
                        <Button
                            variant="outline"
                            size="sm"
                            title="حذف"
                            className="text-destructive hover:text-destructive"
                            onClick={() => setDeletingServiceId(s.id)}
                        >
                            <Trash2 className="h-3.5 w-3.5" />
                        </Button>
                    </div>
                ),
            },
        ],
        [],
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
                branchServicesRoute.index().url,
                { ...(value && { search: value }), ...(filterValues.status && { status: filterValues.status }) },
                { preserveState: true, replace: true },
            );
        }, 400);
    };

    const handleFilterChange = (key: string, val: string) => {
        const next = { ...filterValues, [key]: val };
        setFilterValues(next);
        router.get(
            branchServicesRoute.index().url,
            { ...(search && { search }), ...(next.status && { status: next.status }) },
            { preserveState: true, replace: true },
        );
    };

    const handleClearAll = () => {
        setSearch('');
        setFilterValues({ status: '' });
        if (searchTimeout.current) clearTimeout(searchTimeout.current);
        router.get(branchServicesRoute.index().url, {}, { preserveState: true, replace: true });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="p-6">
                <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold">خدمات الفرع</h1>
                        {userBranch && <p className="text-muted-foreground mt-0.5 text-sm">{userBranch.name}</p>}
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        {selected.length > 0 && (
                            <>
                                <Button size="sm" onClick={() => setBulkOpen(true)}>
                                    <Pencil className="size-4" /> تعديل جماعي ({selected.length})
                                </Button>
                                <Button size="sm" variant="secondary" onClick={() => setConvertOpen(true)}>
                                    <Boxes className="size-4" /> تحويل إلى منتجات ({selected.length})
                                </Button>
                            </>
                        )}
                        <Button size="sm" variant="outline" asChild>
                            <a
                                href={branchServiceRoutes.export.url({
                                    query: { ...(search && { search }), ...(filterValues.status && { status: filterValues.status }) },
                                })}
                            >
                                <Download className="size-4" /> تصدير
                            </a>
                        </Button>
                        <Button size="sm" variant="outline" onClick={() => setImportOpen(true)}>
                            <Upload className="size-4" /> استيراد
                        </Button>
                        <Button size="sm" onClick={openCreate}>
                            <Plus className="size-4" /> إضافة خدمة
                        </Button>
                    </div>
                </div>

                <div className="mb-6">
                    <FilterBar
                        searchable
                        searchPlaceholder="بحث في الخدمات..."
                        searchValue={search}
                        onSearchChange={handleSearchChange}
                        filters={[
                            {
                                key: 'status',
                                placeholder: 'الحالة',
                                options: [
                                    { value: '1', label: 'نشطة' },
                                    { value: '0', label: 'غير نشطة' },
                                ],
                            },
                        ]}
                        filterValues={filterValues}
                        onFilterChange={handleFilterChange}
                        onClearAll={handleClearAll}
                    />
                </div>

                <DataTable
                    key={`${rowsKey}-${tableKey}`}
                    rowOffset={Number(branchServices.meta.from ?? 1) - 1}
                    columns={columns}
                    data={branchServices.data}
                    keyExtractor={(s) => s.id}
                    selectable
                    onSelectionChange={(keys) => setSelectedIds(keys as number[])}
                />

                <TablePagination
                    currentPage={branchServices.meta.current_page as number}
                    totalPages={branchServices.meta.last_page as number}
                    totalItems={branchServices.meta.total as number}
                    from={branchServices.meta.from as number}
                    to={branchServices.meta.to as number}
                    onPageChange={(page) => {
                        router.reload({ data: { page } });
                    }}
                />
            </div>

            <ImportDialog
                open={importOpen}
                onOpenChange={setImportOpen}
                title="استيراد خدمات الفرع"
                description="ملف Excel بثلاث أوراق: «خدمات الفرع» و«عمولات الموظفين» و«عمولات المناديب». المطابقة باسم الخدمة — الموجودة تُحدّث، والاسم الجديد يُنشئ خدمةً مملوكة لفرعك، ولا يُحذف شيء. وعمودٌ غائب عن الملف يُترك كما هو."
                previewUrl={branchServiceRoutes.importPreview.url()}
                commitUrl={branchServiceRoutes.import.url()}
                templateUrl={branchServiceRoutes.importTemplate.url()}
                scope={{
                    options: null,
                    value: '',
                    onChange: () => {},
                    pinnedLabel: userBranch?.name ?? 'فرعك',
                    hint: 'كل صفوف الملف ستُنسب إلى فرعك — لا عمود «فرع» في هذه الورقة.',
                }}
                onImported={() => router.reload()}
            />

            {bulkOpen && (
                <BranchServicesBulkEditDialog
                    ids={selectedIds}
                    onOpenChange={setBulkOpen}
                    onDone={() => {
                        setBulkOpen(false);
                        setSelectedIds([]);
                        setTableKey((k) => k + 1);
                    }}
                />
            )}

            {convertOpen && (
                <ConvertToProductsDialog
                    open
                    onOpenChange={setConvertOpen}
                    services={selected}
                    products={products}
                    categories={productCategories}
                    units={productUnits}
                />
            )}

            {/* Delete confirmation */}
            <Dialog open={!!deletingServiceId} onOpenChange={(open) => !open && setDeletingServiceId(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>تأكيد الحذف</DialogTitle>
                        <DialogDescription>هل أنت متأكد من إزالة خدمة "{deletingService?.serviceTemplateName ?? ''}" من الفرع؟</DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeletingServiceId(null)}>
                            إلغاء
                        </Button>
                        <Button variant="destructive" onClick={handleDelete}>
                            حذف
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Per-employee commission rates for a service */}
            <BranchServiceEmployeesModal
                key={employeesServiceId ?? 'employees'}
                open={!!employeesServiceId}
                onOpenChange={(open) => !open && setEmployeesServiceId(null)}
                branchServiceId={employeesServiceId}
                serviceName={employeesService?.serviceTemplateName ?? ''}
                employees={employees}
                current={employeesServiceId ? (employeeCommissions[employeesServiceId] ?? []) : []}
            />

            {/* Task 153: each agent's commission on the service */}
            <BranchServiceAgentsModal
                key={agentsServiceId ?? 'agents'}
                open={!!agentsServiceId}
                onOpenChange={(open) => !open && setAgentsServiceId(null)}
                branchServiceId={agentsServiceId}
                serviceName={agentsService?.serviceTemplateName ?? ''}
                measured={isMeasured(agentsService?.pricingType ?? 'unit')}
                agents={agents}
                current={agentsServiceId ? (agentCommissions[agentsServiceId] ?? []) : []}
            />

            {/* The stock materials the service consumes (Task 50) */}
            <BranchServiceMaterialsModal
                key={materialsServiceId ?? 'materials'}
                open={!!materialsServiceId}
                onOpenChange={(open) => !open && setMaterialsServiceId(null)}
                branchServiceId={materialsServiceId}
                serviceName={materialsService?.serviceTemplateName ?? ''}
                isSqmService={isMeasured(materialsService?.pricingType ?? 'unit')}
                products={products}
                current={materialsService?.materials ?? []}
            />

            {/* Create / Edit modal */}
            {userBranch && (
                <BranchServiceFormModal
                    key={editingServiceId ?? 'create'}
                    open={formOpen}
                    onOpenChange={(open) => {
                        setFormOpen(open);
                        if (!open) setEditingServiceId(null);
                    }}
                    userBranch={userBranch}
                    serviceTemplates={serviceTemplates}
                    branchService={editingService ?? undefined}
                />
            )}
        </AppLayout>
    );
}
