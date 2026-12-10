<?php

namespace App\Actions\Incentive;

use App\Support\IdList;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * المرشِّحات المشتركة بين شاشة الحوافز وتقريرها: الفرع والموظف والمدى والحالة.
 *
 * أسماء المعاملات هي أسماء صفحات التقارير نفسها (`branch`, `employee`, `from`,
 * `to`) كي تعمل مكوّنات التصفية الجاهزة — `useReportFilters` وشريط المدى — على
 * الشاشتين بلا ترجمةٍ بينهما. وحدود الفرع تُطوى هنا كما في ResolveReportScope:
 * السوبر أدمن وحده يختار فرعاً، وغيره مثبَّتٌ على فرعه.
 *
 * والمدى هنا **اختياري**: شاشة الحوافز قائمةُ إدارةٍ تُفتح على كل الفترات، بخلاف
 * التقارير التي تُفتح على اليوم. من أراد افتراضاً غير الفراغ مرّره صراحةً.
 */
class ResolveIncentiveScope
{
    /**
     * تاسك 246: الفرع والموظف والحالة قوائم («3,7»)، فارغة = الكل. و`branchId` هو
     * الفرع حين يكون واحداً (لقوائم الخيارات)، وإلا null.
     *
     * @return array{isSuper: bool, branchId: ?int, branchIds: list<int>, userIds: list<int>, from: ?Carbon, to: ?Carbon, statuses: list<string>}
     */
    public function handle(Request $request, ?Carbon $defaultFrom = null, ?Carbon $defaultTo = null): array
    {
        $actor = $request->user();
        $isSuper = $actor->roleName?->isSuperAdmin() ?? false;

        $branchIds = $isSuper ? IdList::parse($request->input('branch')) : array_values(array_filter([$actor->branchId]));

        return [
            'isSuper' => $isSuper,
            'branchId' => count($branchIds) === 1 ? $branchIds[0] : null,
            'branchIds' => $branchIds,
            'userIds' => IdList::parse($request->input('employee')),
            'from' => $request->filled('from')
                ? Carbon::parse($request->input('from'))->startOfDay()
                : $defaultFrom?->copy()->startOfDay(),
            'to' => $request->filled('to')
                ? Carbon::parse($request->input('to'))->endOfDay()
                : $defaultTo?->copy()->endOfDay(),
            'statuses' => array_values(array_filter(explode(',', (string) $request->input('status')))),
        ];
    }
}
