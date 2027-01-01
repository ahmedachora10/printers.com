import productRoutes from '@/actions/App/Http/Controllers/ProductController';
import BranchServiceAgentsModal, { type AgentCommission, type BranchAgent } from '@/components/branch-services/branch-service-agents-modal';
import BranchServiceEmployeesModal, {
    type BranchEmployee,
    type EmployeeCommission,
} from '@/components/branch-services/branch-service-employees-modal';
import ColumnsMenu, { arrangeColumns, type ColumnPrefs } from '@/components/columns-menu';
import { DataTable, TablePagination, type ColumnDef } from '@/components/data-table';
import { FilterBar } from '@/components/filter-bar';
import ImportDialog from '@/components/import/import-dialog';
import InputError from '@/components/input-error';
import { KpiCard } from '@/components/kpi-card';
import MasterBranchesModal from '@/components/product-masters/master-branches-modal';
import BulkEditDialog from '@/components/products/bulk-edit-dialog';
import ProductFormModal from '@/components/products/product-form-modal';
import ProductUnitsModal from '@/components/products/product-units-modal';
import SaleSettingsModal from '@/components/products/sale-settings-modal';
import StockAdjustmentModal from '@/components/products/stock-adjustment-modal';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { isMeasured } from '@/lib/service-pricing';
import { postJson } from '@/lib/upload';
import { cn, formatCurrency, formatQty, stockTone } from '@/lib/utils';
import inventory from '@/routes/inventory';
import tableColumns from '@/routes/table-columns';
import { type BreadcrumbItem } from '@/types';
import { type PaginatedProduct, type Product, type ProductMaster } from '@/types/product';
import { type ProductUnit } from '@/types/product-unit';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowLeftRight,
    Banknote,
    Barcode,
    Coins,
    Download,
    History,
    Hourglass,
    Layers,
    Package,
    PackageX,
    Pencil,
    Plus,
    Ruler,
    SlidersHorizontal,
    Store,
    Trash2,
    TrendingUp,
    Truck,
    Undo2,
    Upload,
    UserRoundCheck,
    Users,
} from 'lucide-react';
import { useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'المستودع', href: inventory.products.index().url },
    { title: 'المنتجات', href: inventory.products.index().url },
];

interface Category {
    id: number;
    name: string;
}

interface Branch {
    id: number;
    name: string;
}

/** Task 265: a "unified view" row — a card and its balance in each linked branch. */
interface UnifiedRow {
    masterId: number;
    name: string;
    sku: string;
    stocks: { branchId: number; branch: string | null; stock: number; min: number }[];
    total: number;
}

interface Props {
    items: PaginatedProduct;
    /** Task 266: the alert percentage (yellow) from the settings */
    stockWarningPct: number;
    /** Task 267: may request a transfer to their branch */
    canRequestTransfer: boolean;
    /** Task 273: bulk editing — and what else is the managers' alone: deleting, POS sale, Excel, master cards */
    canBulkEdit: boolean;
    /** Task 312: what a products manager may have been granted; true for the managers */
    canSeeCosts: boolean;
    canAdjustStock: boolean;
    canViewTransfers: boolean;
    /** Task 275: the table's columns as the user saved them */
    columnPrefs: ColumnPrefs | null;
    unified: { data: UnifiedRow[]; meta: Record<string, unknown> } | null;
    /**
     * Task 270: the cards at the top of the screen, on the branch filter's scope —
     * ProductController::stats()
     */
    stats: {
        products: number;
        /** null when costs are hidden (Task 312) */
        costValue: number | null;
        saleValue: number | null;
        outCount: number;
        lowCount: number;
        stagnantValue: number | null;
        pendingTransfers: number;
    };
    categories: Category[];
    units: ProductUnit[];
    /**
     * Task 72: the super admin's branches, to choose the export/import scope — null for whoever is
     * pinned to a branch.
     */
    branches: Branch[] | null;
    ownBranchName?: string | null;
    /**
     * The commissions of the product linked to a service — null for whoever does not manage
     * services
     */
    commissionEditors: {
        branchEmployees: Record<number, BranchEmployee[]>;
        employeeCommissions: Record<number, EmployeeCommission[]>;
        branchAgents: Record<number, BranchAgent[]>;
        agentCommissions: Record<number, AgentCommission[]>;
    } | null;
    filters: {
        search?: string;
        category_id?: string;
        status?: string;
        stock?: string;
        days?: string;
        branch?: string;
        view?: string;
    };
}

/** Task 269: the "stock status" filter — Product::applyStockFilter(). */
const STOCK_FILTERS = [
    { value: 'out', label: 'نافدة' },
    { value: 'low', label: 'تحت الحد الأدنى' },
    { value: 'stagnant', label: 'راكدة' },
    { value: 'damaged', label: 'تالف' },
    { value: 'top', label: 'الأكثر مبيعاً' },
    { value: 'least', label: 'الأقل مبيعاً' },
    { value: 'partial', label: 'غير مرتبطة بكل الفروع' },
    { value: 'price_diff', label: 'أسعارها مختلفة بين الفروع' },
    { value: 'below_cost', label: 'تُباع بأقل من التكلفة' },
    { value: 'no_movement', label: 'بلا أي حركة' },
];
/** The period concerns only what measures sales. */
const PERIOD_STOCK_FILTERS = ['stagnant', 'top', 'least'];

export default function ProductsIndex({
    items,
    unified,
    stockWarningPct,
    canRequestTransfer,
    canBulkEdit,
    canSeeCosts,
    canAdjustStock,
    canViewTransfers,
    columnPrefs,
    stats,
    categories,
    units,
    branches,
    ownBranchName,
    commissionEditors,
    filters,
}: Props) {
    const [employeesOf, setEmployeesOf] = useState<Product | null>(null);
    const [agentsOf, setAgentsOf] = useState<Product | null>(null);
    const [settingsOf, setSettingsOf] = useState<Product | null>(null);
    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<Product | null>(null);
    const [deleting, setDeleting] = useState<Product | null>(null);
    // Task 264: the card's balances in all branches — Task 261's own prop (?master=), for the super
    // admin.
    const [stockOfId, setStockOfId] = useState<number | null>(null);
    const { masterBranches } = usePage<{ masterBranches?: ProductMaster | null }>().props;
    const allBranches = !!branches && !filters.branch;
    // Task 273: the selection stays across pages; the table's key empties it after approval.
    const [selected, setSelected] = useState<number[]>([]);
    const [bulkOpen, setBulkOpen] = useState(false);
    const [tableKey, setTableKey] = useState(0);
    const [colPrefs, setColPrefs] = useState<ColumnPrefs>(columnPrefs ?? { order: [], hidden: [] });
    function saveColPrefs(prefs: ColumnPrefs) {
        setColPrefs(prefs);
        postJson(tableColumns.save.url(), { table: 'products', ...prefs }).catch(() => toast.error('تعذّر حفظ إعداد الأعمدة'));
    }

    function openStock(masterId: number) {
        setStockOfId(masterId);
        router.reload({ data: { master: masterId }, only: ['masterBranches'] });
    }
    const deleteError = usePage().props.errors.product;
    const [adjusting, setAdjusting] = useState<Product | null>(null);
    const [importOpen, setImportOpen] = useState(false);
    const [unitsOpen, setUnitsOpen] = useState(false);
    const [sellingAsService, setSellingAsService] = useState<Product | null>(null);
    const sellForm = useForm({ commission_pct: '' });
    function handleSellAsService() {
        if (!sellingAsService) return;
        sellForm.post(productRoutes.sellAsService.url(sellingAsService.id), {
            preserveScroll: true,
            onSuccess: () => {
                setSellingAsService(null);
                sellForm.reset();
            },
        });
    }

    // Converting again after a stop: the previous percentage is ready in the field.
    function openSellAsService(item: Product) {
        sellForm.setData('commission_pct', item.serviceCommissionPct ? String(item.serviceCommissionPct) : '');
        setSellingAsService(item);
    }

    function openCreate() {
        setEditing(null);
        setFormOpen(true);
    }

    function openEdit(item: Product) {
        setEditing(item);
        setFormOpen(true);
    }

    function handleToggleStatus(item: Product) {
        router.patch(inventory.products.toggleStatus(item.id).url, {}, { preserveScroll: true });
    }

    function handleDelete() {
        if (!deleting) return;
        router.delete(inventory.products.destroy(deleting.id).url, {
            onSuccess: () => setDeleting(null),
        });
    }

    const columns = useMemo<ColumnDef<Product>[]>(
        () => [
            {
                key: 'sku',
                header: 'SKU',
                sortable: true,
                cell: (item) => <span className="text-muted-foreground font-mono text-xs tracking-widest">{item.sku}</span>,
            },
            {
                key: 'name',
                header: 'اسم المنتج',
                sortable: true,
                cell: (item) => (
                    <span className="flex items-center gap-1.5">
                        {branches && item.productMasterId ? (
                            <button
                                type="button"
                                className="font-medium hover:underline"
                                title="أرصدة الفروع"
                                onClick={() => openStock(item.productMasterId!)}
                            >
                                {item.name}
                            </button>
                        ) : (
                            <span className="font-medium">{item.name}</span>
                        )}
                        {/* A product by the meter (Task 51) — its quantities and price are per square or linear meter */}
                        {item.pricingType !== 'unit' && (
                            <span className="rounded-full border px-1.5 py-0.5 text-[10px] leading-4 font-medium text-sky-700 dark:text-sky-400">
                                {item.pricingType === 'linear' ? 'م.ط' : 'م²'}
                            </span>
                        )}
                        {item.soldAsService && (
                            <span
                                title="يُباع في نقطة البيع"
                                className="rounded-full border px-1.5 py-0.5 text-[10px] leading-4 font-medium text-emerald-700 dark:text-emerald-400"
                            >
                                منتج
                            </span>
                        )}
                    </span>
                ),
            },
            ...(allBranches
                ? [{ key: 'branchId', header: 'الفرع', cell: (item: Product) => branches.find((b) => b.id === item.branchId)?.name ?? '—' }]
                : []),
            {
                key: 'categoryName',
                header: 'الفئة',
                cell: (item) => item.categoryName ?? '—',
            },
            {
                key: 'currentStock',
                header: 'المخزون الحالي',
                cell: (item) => (
                    <span className={cn('font-semibold', stockTone(item.currentStock, item.minStockLevel, stockWarningPct))}>
                        {/* Task 267: clicking the balance — movements, branch balances, a transfer request, pending transfers. */}
                        <DropdownMenu dir="rtl">
                            <DropdownMenuTrigger className="cursor-pointer underline decoration-dotted underline-offset-4">
                                {formatQty(item.currentStock)}
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="start">
                                {canAdjustStock && (
                                    <>
                                        <DropdownMenuItem onSelect={() => setAdjusting(item)}>تسوية المخزون</DropdownMenuItem>
                                        <DropdownMenuItem asChild>
                                            <Link href={inventory.stockMovements.index({ query: { product_id: item.id } }).url}>حركة المنتج</Link>
                                        </DropdownMenuItem>
                                    </>
                                )}
                                {item.productMasterId && (
                                    <>
                                        <DropdownMenuItem asChild>
                                            <Link href={inventory.products.index({ query: { view: 'unified', search: item.sku } }).url}>
                                                أرصدة الفروع
                                            </Link>
                                        </DropdownMenuItem>
                                        {canRequestTransfer && (
                                            <DropdownMenuItem asChild>
                                                <Link href={inventory.stockTransfers.index({ query: { request_master: item.productMasterId } }).url}>
                                                    طلب نقل إلى فرعي
                                                </Link>
                                            </DropdownMenuItem>
                                        )}
                                        {canViewTransfers && (
                                            <DropdownMenuItem asChild>
                                                <Link
                                                    href={
                                                        inventory.stockTransfers.index({ query: { master: item.productMasterId, status: 'open' } }).url
                                                    }
                                                >
                                                    طلبات النقل المعلّقة
                                                </Link>
                                            </DropdownMenuItem>
                                        )}
                                    </>
                                )}
                            </DropdownMenuContent>
                        </DropdownMenu>
                        {item.pricingType !== 'unit' && (
                            <span className="text-muted-foreground text-xs"> {item.pricingType === 'linear' ? 'م' : 'م²'}</span>
                        )}
                        {/* Transfers between branches: on its way to the branch, outside its balance until received. */}
                        {item.inTransit > 0 && <span className="block text-xs font-normal text-sky-700">+{formatQty(item.inTransit)} قيد النقل</span>}
                        {/* Task 276: the parts of the balance — what is reserved reduces what is available for sale and does not reduce the balance until drawn. */}
                        {item.reserved > 0 && (
                            <span className="block text-xs font-normal text-amber-700">
                                محجوز {formatQty(item.reserved)} · متاح {formatQty(item.currentStock - item.reserved)}
                            </span>
                        )}
                        {item.onOrder > 0 && (
                            <span className="text-muted-foreground block text-xs font-normal">+{formatQty(item.onOrder)} من الموردين</span>
                        )}
                        {item.damaged > 0 && <span className="block text-xs font-normal text-red-700">تالف {formatQty(item.damaged)}</span>}
                    </span>
                ),
            },
            ...(filters.stock === 'top' || filters.stock === 'least'
                ? [{ key: 'soldQty', header: `المباع (${filters.days ?? 30} يوماً)`, cell: (item: Product) => formatQty(item.soldQty ?? 0) }]
                : []),
            // Task 272: the value of stagnant stock at cost, and the branch that consumes it most —
            // alerted so it can request its transfer.
            ...(filters.stock === 'stagnant'
                ? [
                      ...(canSeeCosts
                          ? [
                                {
                                    key: 'stagnantValue',
                                    header: 'القيمة بالتكلفة',
                                    cell: (item: Product) => formatCurrency(item.currentStock * (item.costPrice ?? 0)),
                                },
                            ]
                          : []),
                      {
                          key: 'topConsumer',
                          header: `الأكثر استهلاكاً (${filters.days ?? 30} يوماً)`,
                          cell: (item: Product) =>
                              item.topConsumer ? (
                                  <span className="flex items-center gap-2">
                                      {item.topConsumer.branch} ({formatQty(item.topConsumer.qty)})
                                      {canBulkEdit && (
                                          <Link
                                              method="post"
                                              as="button"
                                              preserveScroll
                                              className="text-primary text-sm underline"
                                              href={inventory.products.suggestTransfer({ product: item.id, branch: item.topConsumer.branchId }).url}
                                          >
                                              اقترح النقل
                                          </Link>
                                      )}
                                  </span>
                              ) : (
                                  '—'
                              ),
                      },
                  ]
                : []),
            {
                key: 'minStockLevel',
                header: 'الحد الأدنى',
                cell: (item) => formatQty(item.minStockLevel),
            },
            ...(canSeeCosts
                ? [
                      {
                          key: 'costPrice',
                          header: 'سعر التكلفة',
                          cell: (item: Product) => (
                              <span dir="ltr" className="tabular-nums">
                                  {formatCurrency(item.costPrice ?? 0)}
                              </span>
                          ),
                      },
                  ]
                : []),
            {
                key: 'sellingPrice',
                header: 'سعر البيع',
                cell: (item) => (
                    <span dir="ltr" className="tabular-nums">
                        {formatCurrency(item.sellingPrice)}
                    </span>
                ),
            },
            {
                key: 'isActive',
                header: 'الحالة',
                cell: (item) => (
                    <button onClick={() => handleToggleStatus(item)} className="cursor-pointer">
                        {item.isActive ? (
                            <Badge variant="outline" className="gap-1.5 border-green-200 bg-green-50 text-green-700">
                                <span className="inline-block size-1.5 rounded-full bg-green-500" />
                                نشط
                            </Badge>
                        ) : (
                            <Badge variant="outline" className="border-border bg-muted/60 text-muted-foreground gap-1.5">
                                <span className="bg-muted-foreground/50 inline-block size-1.5 rounded-full" />
                                غير نشط
                            </Badge>
                        )}
                    </button>
                ),
            },
            {
                key: 'actions',
                header: '',
                headerClassName: 'w-24',
                cell: (item) => (
                    <div className="flex items-center gap-2">
                        {commissionEditors && item.soldAsService && item.branchServiceId && (
                            <>
                                <Button variant="outline" size="sm" title="عمولات الموظفين" onClick={() => setEmployeesOf(item)}>
                                    <Users className="h-3.5 w-3.5" />
                                </Button>
                                <Button variant="outline" size="sm" title="عمولات المندوبين" onClick={() => setAgentsOf(item)}>
                                    <UserRoundCheck className="h-3.5 w-3.5" />
                                </Button>
                                <Button variant="outline" size="sm" title="إعدادات البيع" onClick={() => setSettingsOf(item)}>
                                    <SlidersHorizontal className="h-3.5 w-3.5" />
                                </Button>
                            </>
                        )}
                        {!canBulkEdit ? null : item.soldAsService ? (
                            <Button
                                variant="outline"
                                size="sm"
                                title="إيقاف البيع في نقطة البيع"
                                onClick={() => router.delete(productRoutes.stopSellingAsService.url(item.id), { preserveScroll: true })}
                            >
                                <Undo2 className="h-3.5 w-3.5" />
                            </Button>
                        ) : (
                            <Button variant="outline" size="sm" title="تفعيل البيع في نقطة البيع" onClick={() => openSellAsService(item)}>
                                <Store className="h-3.5 w-3.5" />
                            </Button>
                        )}
                        {canAdjustStock && (
                            <Button variant="outline" size="sm" title="تسوية المخزون" onClick={() => setAdjusting(item)}>
                                <ArrowLeftRight className="h-3.5 w-3.5" />
                            </Button>
                        )}
                        <Button variant="outline" size="sm" onClick={() => openEdit(item)}>
                            <Pencil className="h-3.5 w-3.5" />
                        </Button>
                        {canBulkEdit && (
                            <Button variant="outline" size="sm" className="text-destructive hover:text-destructive" onClick={() => setDeleting(item)}>
                                <Trash2 className="h-3.5 w-3.5" />
                            </Button>
                        )}
                    </div>
                ),
            },
        ],
        [commissionEditors, allBranches, stockWarningPct, canRequestTransfer, canBulkEdit, canSeeCosts, canAdjustStock, canViewTransfers, filters.stock, filters.days],
    );

    const [search, setSearch] = useState(filters.search ?? '');
    const [filterValues, setFilterValues] = useState<Record<string, string>>({
        category_id: filters.category_id ?? '',
        status: filters.status ?? '',
        stock: filters.stock ?? '',
        days: filters.days ?? '',
        branch: filters.branch ?? '',
        view: filters.view ?? '',
    });
    const searchTimeout = useRef<ReturnType<typeof setTimeout>>(null);
    const pageMeta = (unified ?? items).meta;

    const buildQuery = (values: Record<string, string>, term: string) => ({
        ...(term && { search: term }),
        ...(values.category_id && { category_id: values.category_id }),
        ...(values.status && { status: values.status }),
        ...(values.stock && { stock: values.stock }),
        ...(values.stock && PERIOD_STOCK_FILTERS.includes(values.stock) && values.days && { days: values.days }),
        ...(values.branch && { branch: values.branch }),
        ...(values.view && { view: values.view }),
    });

    const handleSearchChange = (value: string) => {
        setSearch(value);
        if (searchTimeout.current) clearTimeout(searchTimeout.current);
        searchTimeout.current = setTimeout(() => {
            router.get(inventory.products.index().url, buildQuery(filterValues, value), {
                preserveState: true,
                replace: true,
            });
        }, 400);
    };

    const handleFilterChange = (key: string, val: string) => {
        const next = { ...filterValues, [key]: val };
        setFilterValues(next);
        router.get(inventory.products.index().url, buildQuery(next, search), {
            preserveState: true,
            replace: true,
        });
    };

    const handleClearAll = () => {
        setSearch('');
        setFilterValues({ category_id: '', status: '', stock: '', days: '', branch: '', view: filterValues.view });
        if (searchTimeout.current) clearTimeout(searchTimeout.current);
        router.get(inventory.products.index().url, buildQuery({ view: filterValues.view }, ''), { preserveState: true, replace: true });
    };

    // Task 72: the import lands on a single branch. The super admin names it in the dialog — the
    // screen's filter is only an opening suggestion — and a branch manager is told their branch's
    // name.
    const [importBranch, setImportBranch] = useState(filters.branch ?? '');

    // Exports what you own: the manager's branch, or what the super admin's filter selects (and all
    // branches without a filter). The export follows the screen: the same search and filters, all
    // pages.
    const exportUrl = productRoutes.export.url({ query: buildQuery(filterValues, search) });

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <div className="p-6">
                <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
                    <h1 className="text-2xl font-bold">المنتجات</h1>
                    <div className="flex flex-wrap items-center gap-2">
                        {canBulkEdit && (
                            <Button variant="outline" size="sm" asChild>
                                <Link href={inventory.productMasters.index().url}>
                                    <Layers className="size-4" /> البطاقات الرئيسية
                                </Link>
                            </Button>
                        )}
                        {canViewTransfers && (
                            <Button variant="outline" size="sm" asChild>
                                <Link href={inventory.stockTransfers.index().url}>
                                    <Truck className="size-4" /> النقل بين الفروع
                                </Link>
                            </Button>
                        )}
                        {canAdjustStock && (
                            <Button variant="outline" size="sm" asChild>
                                <Link href={inventory.stockMovements.index().url}>
                                    <History className="size-4" /> تحركات المخزون
                                </Link>
                            </Button>
                        )}
                        {/* The super admin alone (branches ≠ null) — units are general for every branch. */}
                        {branches && (
                            <Button variant="outline" size="sm" onClick={() => setUnitsOpen(true)}>
                                <Ruler className="size-4" /> وحدات القياس
                            </Button>
                        )}
                        {canBulkEdit && (
                            <>
                                <Button variant="outline" size="sm" onClick={() => setImportOpen(true)}>
                                    <Upload className="size-4" /> استيراد الكل
                                </Button>
                                <Button variant="outline" size="sm" asChild>
                                    <a href={exportUrl}>
                                        <Download className="size-4" /> تصدير الكل
                                    </a>
                                </Button>
                            </>
                        )}
                        <Button size="sm" onClick={openCreate}>
                            <Plus className="size-4" /> إضافة منتج
                        </Button>
                    </div>
                </div>

                <div className="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <KpiCard icon={<Package className="size-4" />} label="المنتجات" value={stats.products.toLocaleString('ar')} />
                    {stats.costValue !== null && stats.saleValue !== null && (
                        <>
                            <KpiCard icon={<Coins className="size-4" />} label="قيمة المخزون بالتكلفة" value={formatCurrency(stats.costValue)} />
                            <KpiCard
                                icon={<Banknote className="size-4" />}
                                label="قيمته بسعر البيع (قبل الضريبة)"
                                value={formatCurrency(stats.saleValue)}
                            />
                            <KpiCard
                                icon={<TrendingUp className="size-4" />}
                                label="الربح المتوقع (قبل المصروفات)"
                                value={formatCurrency(stats.saleValue - stats.costValue)}
                                valueClass={stats.saleValue < stats.costValue ? 'text-red-600' : 'text-green-600'}
                            />
                        </>
                    )}
                    <KpiCard
                        icon={<PackageX className="size-4" />}
                        label="نافدة"
                        value={stats.outCount.toLocaleString('ar')}
                        valueClass={stats.outCount > 0 ? 'text-red-600' : undefined}
                    />
                    <KpiCard
                        icon={<AlertTriangle className="size-4" />}
                        label="تحت الحد الأدنى"
                        value={stats.lowCount.toLocaleString('ar')}
                        valueClass={stats.lowCount > 0 ? 'text-orange-600' : undefined}
                    />
                    {stats.stagnantValue !== null && (
                        <KpiCard
                            icon={<Hourglass className="size-4" />}
                            label={`قيمة الراكد (${filters.days === '365' ? 'سنة' : `${filters.days ?? 30} يوماً`})`}
                            value={formatCurrency(stats.stagnantValue)}
                        />
                    )}
                    <KpiCard icon={<Truck className="size-4" />} label="طلبات نقل معلّقة" value={stats.pendingTransfers.toLocaleString('ar')} />
                </div>

                <div className="mb-6">
                    <FilterBar
                        searchable
                        searchPlaceholder="بحث بالاسم أو SKU..."
                        searchValue={search}
                        onSearchChange={handleSearchChange}
                        filters={[
                            {
                                key: 'category_id',
                                placeholder: 'الفئة',
                                searchable: true,
                                options: categories.map((c) => ({ value: c.id.toString(), label: c.name })),
                            },
                            {
                                key: 'status',
                                placeholder: 'الحالة',
                                options: [
                                    { value: '1', label: 'نشط' },
                                    { value: '0', label: 'غير نشط' },
                                ],
                            },
                            { key: 'stock', placeholder: 'حالة المخزون', options: STOCK_FILTERS.filter((f) => canSeeCosts || f.value !== 'below_cost') },
                            ...(PERIOD_STOCK_FILTERS.includes(filterValues.stock)
                                ? [
                                      {
                                          key: 'days',
                                          placeholder: 'خلال 30 يوماً',
                                          options: [60, 90, 180, 365].map((d) => ({
                                              value: d.toString(),
                                              label: d === 365 ? 'خلال سنة' : `خلال ${d} يوماً`,
                                          })),
                                      },
                                  ]
                                : []),
                            // The branch filter is for the super admin alone — whoever is pinned to
                            // a branch sees only it anyway.
                            ...(branches
                                ? [
                                      {
                                          key: 'branch',
                                          placeholder: 'الفرع',
                                          options: branches.map((b) => ({ value: b.id.toString(), label: b.name })),
                                      },
                                  ]
                                : []),
                        ]}
                        filterValues={filterValues}
                        onFilterChange={handleFilterChange}
                        onClearAll={handleClearAll}
                    />
                </div>

                {/* Task 265: switching between the detailed view (a row per branch) and the unified one (a row per card). */}
                <div className="mb-3 flex gap-1">
                    <Button size="sm" variant={unified ? 'outline' : 'default'} onClick={() => handleFilterChange('view', '')}>
                        تفصيلي
                    </Button>
                    <Button size="sm" variant={unified ? 'default' : 'outline'} onClick={() => handleFilterChange('view', 'unified')}>
                        موحّد
                    </Button>
                    {!unified && (
                        <div className="ms-auto">
                            <ColumnsMenu columns={columns} prefs={colPrefs} onChange={saveColPrefs} />
                        </div>
                    )}
                </div>

                {unified ? (
                    <DataTable
                        rowOffset={Number(unified.meta.from ?? 1) - 1}
                        columns={[
                            { key: 'name', header: 'المنتج', cell: (row: UnifiedRow) => <span className="font-medium">{row.name}</span> },
                            { key: 'sku', header: 'SKU', cell: (row: UnifiedRow) => <span className="font-mono text-xs">{row.sku}</span> },
                            {
                                // Task 308: under each other, so more branches never widen the table.
                                key: 'stocks',
                                header: 'الكمية في الفروع',
                                cell: (row: UnifiedRow) => (
                                    <ul className="max-w-sm min-w-56 divide-y">
                                        {row.stocks.map((s) => (
                                            <li key={s.branchId} className="flex items-center justify-between gap-4 py-1">
                                                <span className="text-muted-foreground text-sm">{s.branch ?? '—'}</span>
                                                <span className={cn('font-semibold', stockTone(s.stock, s.min, stockWarningPct))}>
                                                    {formatQty(s.stock)}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                ),
                            },
                            {
                                key: 'total',
                                header: 'الإجمالي',
                                cell: (row: UnifiedRow) => <span className="font-semibold">{formatQty(row.total)}</span>,
                            },
                        ]}
                        data={unified.data}
                        keyExtractor={(row) => row.masterId}
                    />
                ) : (
                    <>
                        {selected.length > 0 && (
                            <div className="bg-muted/50 mb-2 flex flex-wrap items-center gap-2 rounded-md border p-2 text-sm">
                                <span className="font-medium">محدَّد {selected.length}</span>
                                {canBulkEdit && (
                                    <>
                                        <Button size="sm" onClick={() => setBulkOpen(true)}>
                                            تعديل جماعي
                                        </Button>
                                        <Button size="sm" variant="outline" asChild>
                                            <a href={productRoutes.export.url({ query: { ids: selected } })}>
                                                <Download className="size-4" /> تصدير المحدَّد
                                            </a>
                                        </Button>
                                    </>
                                )}
                                <Button size="sm" variant="outline" asChild>
                                    <a href={productRoutes.barcodes.url({ query: { ids: selected } })} target="_blank" rel="noreferrer">
                                        <Barcode className="size-4" /> طباعة الباركود
                                    </a>
                                </Button>
                            </div>
                        )}
                        <DataTable
                            key={tableKey}
                            rowOffset={Number(items.meta.from ?? 1) - 1}
                            columns={arrangeColumns(columns, colPrefs).filter((c) => !colPrefs.hidden.includes(c.key))}
                            data={items.data}
                            keyExtractor={(item) => item.id}
                            selectable
                            onSelectionChange={(keys) => setSelected(keys as number[])}
                        />
                    </>
                )}

                <TablePagination
                    currentPage={pageMeta.current_page as number}
                    totalPages={pageMeta.last_page as number}
                    totalItems={pageMeta.total as number}
                    from={pageMeta.from as number}
                    to={pageMeta.to as number}
                    onPageChange={(page) => {
                        router.reload({ data: { page } });
                    }}
                />
            </div>

            <Dialog open={!!deleting} onOpenChange={(open) => !open && setDeleting(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>تأكيد الحذف</DialogTitle>
                        <DialogDescription>هل أنت متأكد من حذف المنتج "{deleting?.name}"؟ لا يمكن التراجع عن هذا الإجراء.</DialogDescription>
                    </DialogHeader>
                    <InputError message={deleteError} />
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleting(null)}>
                            إلغاء
                        </Button>
                        <Button variant="destructive" onClick={handleDelete}>
                            حذف
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={!!sellingAsService} onOpenChange={(open) => !open && setSellingAsService(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>تفعيل البيع في نقطة البيع: "{sellingAsService?.name}"</DialogTitle>
                        <DialogDescription>
                            يظهر المنتج في شاشة بيع الخدمات بسعر بيعه، ويُسحب من مخزونه مع أول دفعة. العمولة من الربح بعد طرح سعر التكلفة، ويمكن إلغاء
                            الطرح من «إعدادات البيع» بعد التفعيل.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="commission_pct">نسبة عمولة الموظفين %</Label>
                        <Input
                            id="commission_pct"
                            type="number"
                            min={0}
                            max={100}
                            step="0.01"
                            value={sellForm.data.commission_pct}
                            onChange={(e) => sellForm.setData('commission_pct', e.target.value)}
                            placeholder="فارغ = عمولة كل موظف الأساسية"
                        />
                        {sellForm.errors.commission_pct && <p className="text-destructive text-sm">{sellForm.errors.commission_pct}</p>}
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setSellingAsService(null)}>
                            إلغاء
                        </Button>
                        <Button onClick={handleSellAsService} disabled={sellForm.processing}>
                            تفعيل
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {bulkOpen && (
                <BulkEditDialog
                    ids={selected}
                    categories={categories}
                    branches={branches}
                    onOpenChange={setBulkOpen}
                    onDone={() => (setBulkOpen(false), setSelected([]), setTableKey((k) => k + 1))}
                />
            )}
            <ImportDialog
                open={importOpen}
                onOpenChange={setImportOpen}
                title="استيراد المنتجات"
                description="ملف Excel بأعمدة المنتج. المطابقة بـSKU داخل الفرع: الموجود يُحدّث والجديد يُضاف، ولا يُحذف شيء. ولتغيير الرموز (لمدير النظام): غيّر عمود SKU واترك الاسم كما هو، فيتغيّر الرمز في كل الفروع. وعمود «المخزون الحالي» يُسجَّل رصيداً افتتاحياً للمنتج الذي لا حركات مخزون له، وغيره يُعدَّل من جرد المخزون. وعمود «تفعيل البيع في نقطة البيع»: 1 = مفعّل، وفارغ = غير مفعّل ويتوقف بيعه. وعمود «عمولة الموظفين %»: النسبة المكتوبة تُطبق على كل الموظفين، وفارغ = العمولة الأساسية لكل موظف. وعمود «خصم الخامات من العمولة»: 1 = يُخصم، و0 = العمولة على البيع كاملاً، وفارغ = يبقى كما هو."
                previewUrl={productRoutes.importPreview.url()}
                commitUrl={productRoutes.import.url()}
                templateUrl={productRoutes.importTemplate.url()}
                payload={{ branch: importBranch }}
                scope={{
                    options: branches ? branches.map((b) => ({ value: String(b.id), label: b.name })) : null,
                    value: importBranch,
                    onChange: setImportBranch,
                    pinnedLabel: ownBranchName ?? 'فرعك',
                    hint: 'كل صفوف الملف ستُنسب إلى هذا الفرع — عمود «الفرع» في ملف التصدير للقراءة فقط.',
                }}
                onImported={() => router.reload()}
            />

            {stockOfId && masterBranches?.id === stockOfId && (
                <MasterBranchesModal master={masterBranches} branches={branches} onClose={() => setStockOfId(null)} />
            )}
            <ProductFormModal
                key={editing?.id ?? 'create'}
                open={formOpen}
                onOpenChange={setFormOpen}
                product={editing ?? undefined}
                categories={categories}
                units={units}
                branches={branches}
                lockShared={!branches}
                showCost={canSeeCosts}
            />

            {branches && <ProductUnitsModal open={unitsOpen} onOpenChange={setUnitsOpen} units={units} />}

            {commissionEditors && (
                <>
                    <BranchServiceEmployeesModal
                        key={employeesOf?.id ?? 'employees'}
                        open={!!employeesOf}
                        onOpenChange={(open) => !open && setEmployeesOf(null)}
                        branchServiceId={employeesOf?.branchServiceId ?? null}
                        serviceName={employeesOf?.name ?? ''}
                        employees={employeesOf ? (commissionEditors.branchEmployees[employeesOf.branchId] ?? []) : []}
                        current={employeesOf?.branchServiceId ? (commissionEditors.employeeCommissions[employeesOf.branchServiceId] ?? []) : []}
                    />
                    <BranchServiceAgentsModal
                        key={agentsOf?.id ?? 'agents'}
                        open={!!agentsOf}
                        onOpenChange={(open) => !open && setAgentsOf(null)}
                        branchServiceId={agentsOf?.branchServiceId ?? null}
                        serviceName={agentsOf?.name ?? ''}
                        measured={isMeasured(agentsOf?.pricingType ?? 'unit')}
                        agents={agentsOf ? (commissionEditors.branchAgents[agentsOf.branchId] ?? []) : []}
                        current={agentsOf?.branchServiceId ? (commissionEditors.agentCommissions[agentsOf.branchServiceId] ?? []) : []}
                    />
                </>
            )}

            {settingsOf && <SaleSettingsModal key={settingsOf.id} product={settingsOf} onOpenChange={(open) => !open && setSettingsOf(null)} />}

            <StockAdjustmentModal
                key={adjusting?.id ?? 'adjust'}
                open={!!adjusting}
                onOpenChange={(open) => !open && setAdjusting(null)}
                product={adjusting ?? undefined}
                showCost={canSeeCosts}
            />
        </AppLayout>
    );
}
