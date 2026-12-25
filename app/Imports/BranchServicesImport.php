<?php

namespace App\Imports;

use App\Imports\Sheets\BranchServiceAgentCommissionsSheetImport;
use App\Imports\Sheets\BranchServiceCommissionsSheetImport;
use App\Imports\Sheets\BranchServicesSheetImport;
use App\Models\Branch;
use App\Support\Import\ImportReport;
use Maatwebsite\Excel\Concerns\SkipsUnknownSheets;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * One branch's services from the two sheets BranchServicesExport writes.
 *
 * Add and update only — no deletion: a service missing from the file stays attached to the branch,
 * since it has invoice lines and paid commissions. Whoever wants it detached does so from the
 * screen.
 *
 * The two sheets share one report so the user sees the whole file's outcome in one dialog; and the
 * order is deliberate: services first, so the commissions sheet finds the service the same file
 * created a moment earlier.
 *
 * The keys are numbers, not names: sheets are matched by index rather than sheet name, so a user
 * who renamed their sheets does not lose the import. SkipsUnknownSheets lets a file with a single
 * sheet (services alone) pass instead of being refused.
 */
class BranchServicesImport implements SkipsUnknownSheets, WithMultipleSheets
{
    public readonly ImportReport $report;

    public function __construct(private readonly int $branchId, bool $dryRun = false)
    {
        $this->report = (new ImportReport($dryRun))
            ->declareCounter('servicesCreated', 'خدمات جديدة', 'success')
            ->declareCounter('servicesUpdated', 'خدمات محدَّثة', 'info')
            ->declareCounter('templatesCreated', 'قوالب خدمات أُنشئت', 'success')
            ->declareCounter('commissionsSet', 'عمولات موظفين محدَّثة', 'info')
            ->declareCounter('agentCommissionsSet', 'عمولات مناديب محدَّثة', 'info')
            ->declareCounter('commissionsCleared', 'عمولات أُزيلت', 'warning')
            ->declareCounter('skipped', 'صفوف متجاهَلة', 'warning');
    }

    /** @return array<int, object> */
    public function sheets(): array
    {
        // A file exported from another branch builds this branch's services, but its people's
        // commissions do not move.
        $branchName = (string) Branch::query()->whereKey($this->branchId)->value('name');

        return [
            0 => new BranchServicesSheetImport($this->branchId, $this->report),
            1 => new BranchServiceCommissionsSheetImport($this->branchId, $branchName, $this->report),
            2 => new BranchServiceAgentCommissionsSheetImport($this->branchId, $branchName, $this->report),
        ];
    }

    /** A sheet the file does not carry: nothing is imported from it, and no error is raised over it. */
    public function onUnknownSheet($sheetName): void {}
}
