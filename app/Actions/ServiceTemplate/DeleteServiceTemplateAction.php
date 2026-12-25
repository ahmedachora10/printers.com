<?php

namespace App\Actions\ServiceTemplate;

use App\Models\ServiceTemplate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeleteServiceTemplateAction
{
    /**
     * Branch links and what follows them (employee and agent commissions, materials, favourites)
     * are deleted by database cascade; the only blocker is one of the branch services being on an
     * invoice.
     */
    public function handle(ServiceTemplate $serviceTemplate): void
    {
        $branchServiceIds = DB::table('branch_services')->where('service_template_id', $serviceTemplate->id)->pluck('id');

        $invoiced = DB::table('service_invoice_lines')->whereIn('branch_service_id', $branchServiceIds)->exists()
            || DB::table('service_invoice_helpers')->whereIn('branch_service_id', $branchServiceIds)->exists();

        if ($invoiced) {
            throw ValidationException::withMessages([
                'service_template' => 'لا يمكن حذف قالب الخدمة لأنه مستخدم في فواتير.',
            ]);
        }

        DB::transaction(fn (): bool => $serviceTemplate->delete());
    }
}
