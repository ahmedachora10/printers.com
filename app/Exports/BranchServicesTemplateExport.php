<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * The branch services import template: the export's own sheets, empty, each with an example row.
 *
 * The headings are taken from BranchServicesExport rather than written here, since a template that
 * disagrees with the export is a trap.
 */
class BranchServicesTemplateExport implements WithMultipleSheets
{
    /** @return array<int, object> */
    public function sheets(): array
    {
        return [
            new ImportTemplateExport(
                BranchServicesExport::serviceHeadings(),
                [['طباعة ملونة A4', '10.00', '15.00', '', '', 'بالوحدة', '0.00', '0.00', 0, 0, '0.00', 'وجه واحد | وجهين', 1]],
                BranchServicesExport::SERVICES_SHEET,
            ),
            new ImportTemplateExport(
                BranchServicesExport::commissionHeadings(),
                [['طباعة ملونة A4', 'أحمد علي', 'ahmed', '12.00']],
                BranchServicesExport::COMMISSIONS_SHEET,
            ),
            new ImportTemplateExport(
                BranchServicesExport::agentCommissionHeadings(),
                [['طباعة ملونة A4', 'مكتب النور', 'alnoor', 'نسبة مئوية', '5.00']],
                BranchServicesExport::AGENT_COMMISSIONS_SHEET,
            ),
        ];
    }
}
