<?php

namespace App\Imports\Sheets;

use App\Actions\UserService\SyncUserServiceCommissionsAction;
use App\Enums\Roles;
use App\Imports\Concerns\ReadsArabicHeadings;
use App\Models\BranchService;
use App\Models\User;
use App\Support\Import\ImportReport;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

/**
 * The second sheet: a specific employee's commission rate on a specific service (Task M15).
 *
 * No row = zero percent for that employee on that service (the zero fallback), so **a deliberately
 * emptied cell deletes the row** rather than being ignored: it is the only way to say "stop this
 * employee's commission on this service" from within the file. An employee missing from the sheet
 * does not mean that — the import only touches what appears in it.
 *
 * The employee is matched by username first because it is unique across the whole table, then by
 * name within the branch; two identical names in one branch stop the row rather than guessing which
 * was meant.
 */
class BranchServiceCommissionsSheetImport implements ToCollection, WithHeadingRow
{
    use ReadsArabicHeadings;

    public const SERVICE = ['الخدمة', 'اسم الخدمة', 'service'];

    public const EMPLOYEE = ['الموظف', 'اسم الموظف', 'employee'];

    public const USERNAME = ['اسم المستخدم', 'username'];

    public const COMMISSION = ['نسبة العمولة', 'العمولة', 'commission_pct'];

    /**
     * The exported file's branch: empty or missing = this branch (files from before the column, and
     * the template).
     */
    public const BRANCH = ['الفرع', 'branch'];

    /** @var array<string, int|null> */
    private array $serviceCache = [];

    /** @var array<string, int|false|null> */
    private array $employeeCache = [];

    public function __construct(
        private readonly int $branchId,
        private readonly string $branchName,
        private readonly ImportReport $report,
    ) {}

    /** @param  Collection<int, Collection<string, mixed>>  $rows */
    public function collection(Collection $rows): void
    {
        $sync = app(SyncUserServiceCommissionsAction::class);

        foreach ($rows as $index => $row) {
            $this->importRow($row, $index + 2, $sync);
        }
    }

    /** @param  Collection<string, mixed>  $row */
    private function importRow(Collection $row, int $number, SyncUserServiceCommissionsAction $sync): void
    {
        if ($row->filter(fn ($value) => trim((string) $value) !== '')->isEmpty()) {
            return; // An empty row at the end of the sheet
        }

        $serviceName = $this->cell($row, self::SERVICE);
        $employeeName = $this->cell($row, self::EMPLOYEE);
        $username = $this->cell($row, self::USERNAME);
        $label = trim(($serviceName ?? '—').' — '.($employeeName ?? $username ?? '—'));

        if ($serviceName === null || ($employeeName === null && $username === null)) {
            $this->report->skip($number, $label, 'الصف بلا اسم خدمة أو بلا موظف');

            return;
        }

        $sourceBranch = $this->cell($row, self::BRANCH);

        if ($sourceBranch !== null && $sourceBranch !== $this->branchName) {
            $this->report->skip($number, $label, 'عمولة من فرع آخر ('.$sourceBranch.') — تُستورد الخدمات وحدها');

            return;
        }

        // The first sheet is imported before this one, so a service the same file created exists
        // here — but the cache is filled after that import, not before it.
        $branchServiceId = $this->resolveService($serviceName);

        if ($branchServiceId === null) {
            $this->report->skip($number, $label, 'الخدمة غير مرتبطة بهذا الفرع: '.$serviceName);

            return;
        }

        $userId = $this->resolveEmployee($username, $employeeName);

        if ($userId === false) {
            $this->report->skip($number, $label, 'أكثر من موظف بهذا الاسم — استخدم عمود «اسم المستخدم»');

            return;
        }

        if ($userId === null) {
            $this->report->skip($number, $label, 'موظف غير معروف في هذا الفرع: '.($username ?? $employeeName));

            return;
        }

        $commission = $this->money($row, self::COMMISSION);

        if ($commission === false) {
            $this->report->skip($number, $label, 'نسبة عمولة غير رقمية');

            return;
        }

        if ($commission !== null && ($commission < 0 || $commission > 100)) {
            $this->report->skip($number, $label, 'نسبة العمولة يجب أن تكون بين 0 و100');

            return;
        }

        $sync->handle([[
            'user_id' => $userId,
            'branch_service_id' => $branchServiceId,
            'commission_pct' => $commission,
        ]]);

        $this->report->count($commission === null ? 'commissionsCleared' : 'commissionsSet');
        $this->report->row($number, $label, 'update');
    }

    private function resolveService(string $name): ?int
    {
        return $this->serviceCache[$name] ??= BranchService::query()
            ->where('branch_id', $this->branchId)
            ->whereHas('serviceTemplate', fn ($query) => $query->where('name', $name))
            ->value('id');
    }

    /** false when the name is shared within the branch, and null when it was not recognized at all. */
    private function resolveEmployee(?string $username, ?string $name): int|false|null
    {
        $key = $username ?? '@'.$name;

        if (array_key_exists($key, $this->employeeCache)) {
            return $this->employeeCache[$key];
        }

        $employees = User::query()
            ->where('branch_id', $this->branchId)
            ->whereHas('roles', fn ($query) => $query->where('name', Roles::EMPLOYEE->value))
            ->when(
                $username !== null,
                fn ($query) => $query->where('username', $username),
                fn ($query) => $query->where('name', $name),
            )
            ->pluck('id');

        return $this->employeeCache[$key] = match (true) {
            $employees->count() > 1 => false,
            $employees->isEmpty() => null,
            default => (int) $employees->first(),
        };
    }
}
