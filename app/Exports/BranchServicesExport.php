<?php

namespace App\Exports;

use App\Exports\Sheets\ReportSheet;
use App\Models\AgentService;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\UserService;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * One branch's services in two sheets that import back exactly as they were exported.
 *
 * Splitting the sheets is not cosmetic: the first has a row per service, the second a row per
 * (service × employee) — cramming both into one would repeat the service settings on every
 * employee, giving a single service two conflicting versions of "maximum discount" in the same
 * file.
 *
 * There is no "branch" column in the services sheet: the import lands on the importer's branch
 * whatever the file's origin, which is how a new branch is built from an existing one's file. The
 * commission sheets do carry it: a commission belonging to another branch's people does not move
 * with it, and the column is how the import knows.
 */
class BranchServicesExport implements WithMultipleSheets
{
    public const SERVICES_SHEET = 'خدمات الفرع';

    public const COMMISSIONS_SHEET = 'عمولات الموظفين';

    /** Task 153: every agent's commission on every service — a row per (service × agent). */
    public const AGENT_COMMISSIONS_SHEET = 'عمولات المناديب';

    /** The separator of note examples within a single cell — read by the import itself. */
    public const NOTE_SEPARATOR = ' | ';

    /** @param  array<string, mixed>  $filters  Screen filters — BranchService::scopeFilteredBy() */
    public function __construct(
        private readonly int $branchId,
        private readonly array $filters = [],
    ) {}

    /** @return array<int, string> */
    public static function serviceHeadings(): array
    {
        return [
            'الخدمة',
            'نسبة العمولة',
            'أقصى خصم',
            'أعلى سعر',
            'أقل سعر',
            'نوع التسعير',
            'سعر المتر',
            'عمولة الوكيل للمتر',
            'لها خامات',
            'تكلفة الخامات',
            'أمثلة الملاحظات',
            'نشط',
        ];
    }

    /** @return array<int, string> */
    public static function commissionHeadings(): array
    {
        return ['الخدمة', 'الموظف', 'اسم المستخدم', 'نسبة العمولة', 'الفرع'];
    }

    /** @return array<int, string> */
    public static function agentCommissionHeadings(): array
    {
        return ['الخدمة', 'المندوب', 'اسم المستخدم', 'نوع العمولة', 'قيمة العمولة', 'الفرع'];
    }

    /** @return array<int, object> */
    public function sheets(): array
    {
        $services = $this->services();
        $branch = (string) Branch::query()->whereKey($this->branchId)->value('name');

        // The screen filter narrows the services sheet only; the commission sheets stay complete.
        $listed = $this->filters === [] ? $services : $services->whereIn('id', BranchService::query()
            ->where('branch_id', $this->branchId)
            ->filteredBy($this->filters)
            ->pluck('id'))->values();

        return [
            new ReportSheet(self::SERVICES_SHEET, self::serviceHeadings(), $this->serviceRows($listed)),
            new ReportSheet(self::COMMISSIONS_SHEET, self::commissionHeadings(), $this->commissionRows($services, $branch)),
            new ReportSheet(self::AGENT_COMMISSIONS_SHEET, self::agentCommissionHeadings(), $this->agentCommissionRows($services, $branch)),
        ];
    }

    /** @return Collection<int, BranchService> */
    private function services(): Collection
    {
        return BranchService::query()
            ->where('branch_id', $this->branchId)
            ->servicesOnly()
            ->with(['serviceTemplate', 'userCommissions.user', 'agentCommissions.agent'])
            ->get()
            ->sortBy(fn (BranchService $service) => $service->serviceTemplate?->name)
            ->values();
    }

    /**
     * @param  Collection<int, BranchService>  $services
     * @return Collection<int, array<int, mixed>>
     */
    private function serviceRows(Collection $services): Collection
    {
        return $services->map(fn (BranchService $service) => [
            $service->serviceTemplate?->name,
            $this->number($service->base_commission_pct),
            $this->number($service->max_discount_pct),
            // Empty = open on that side. A zero here would have been read as a real cap.
            $service->max_selling_price !== null ? $this->number($service->max_selling_price) : '',
            $service->min_selling_price !== null ? $this->number($service->min_selling_price) : '',
            $service->pricing_type?->label(),
            $this->number($service->price_per_sqm),
            $this->number($service->agent_commission_per_sqm),
            $service->has_materials ? 1 : 0,
            $this->number($service->materials_cost),
            implode(self::NOTE_SEPARATOR, $service->note_examples ?? []),
            $service->is_active ? 1 : 0,
        ]);
    }

    /**
     * @param  Collection<int, BranchService>  $services
     * @return Collection<int, array<int, mixed>>
     */
    private function commissionRows(Collection $services, string $branch): Collection
    {
        return $services->flatMap(fn (BranchService $service) => $service->userCommissions
            ->filter(fn (UserService $rate) => $rate->user !== null)
            ->sortBy(fn (UserService $rate) => $rate->user->name)
            ->map(fn (UserService $rate) => [
                $service->serviceTemplate?->name,
                $rate->user->name,
                $rate->user->username,
                $this->number($rate->commission_override_pct),
                $branch,
            ])
            ->values());
    }

    /**
     * @param  Collection<int, BranchService>  $services
     * @return Collection<int, array<int, mixed>>
     */
    private function agentCommissionRows(Collection $services, string $branch): Collection
    {
        return $services->flatMap(fn (BranchService $service) => $service->agentCommissions
            ->filter(fn (AgentService $rate) => $rate->agent !== null)
            ->sortBy(fn (AgentService $rate) => $rate->agent->name)
            ->map(fn (AgentService $rate) => [
                $service->serviceTemplate?->name,
                $rate->agent->name,
                $rate->agent->username,
                $rate->commission_type->label(),
                $this->number($rate->commission_value),
                $branch,
            ])
            ->values());
    }

    /**
     * A number with a latin decimal point and no thousands separators — it comes back from Excel as
     * a number, not text.
     */
    private function number(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
