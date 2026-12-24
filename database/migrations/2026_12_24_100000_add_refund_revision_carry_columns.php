<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * تاسك 283 (أجوبة العميل 24/12/2026).
 *
 * - account_reconciliations.figures_changed_at: مرتجعٌ عُدِّل بعد الاعتماد فخالفت أرقامُ
 *   النظام المجمَّد — علامةٌ يراجعها المدير.
 * - incentive_plans.carry_due: ما يُخصم من مكافأة الموظف التالية (تعديل مرتجعٍ أنزل
 *   مستحقَّ خطةٍ مصروفة). carry_settled: ما سُوّي منه — سالبٌ على الخطة التي زاد صرفها،
 *   موجبٌ على التي خُصم من مكافأتها — فتبقى bonus_payments نقداً خرج فعلاً ولا تُمسّ.
 * - الفهرس الفريد (الخطة، الشريحة) يُرفع: شريحةٌ سُوّي خصمها ثم رُدّ المرتجع تُصرف ثانية.
 *   المانع من الصرف مرتين قفلُ الخطة وpayableNow في PayBonusAction.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_reconciliations', function (Blueprint $table) {
            $table->timestamp('figures_changed_at')->nullable()->after('approved_at');
        });

        Schema::table('incentive_plans', function (Blueprint $table) {
            $table->decimal('carry_due', 12, 2)->default(0)->after('achieved_amount');
            $table->decimal('carry_settled', 12, 2)->default(0)->after('carry_due');
        });

        // MySQL 1553: المفتاح الأجنبي يحتاج فهرساً قبل إسقاط الفريد.
        Schema::table('bonus_payments', fn (Blueprint $table) => $table->index('incentive_plan_id'));
        Schema::table('bonus_payments', fn (Blueprint $table) => $table->dropUnique(['incentive_plan_id', 'tier_number']));
    }

    public function down(): void
    {
        Schema::table('bonus_payments', fn (Blueprint $table) => $table->unique(['incentive_plan_id', 'tier_number']));
        Schema::table('bonus_payments', fn (Blueprint $table) => $table->dropIndex(['incentive_plan_id']));
        Schema::table('incentive_plans', fn (Blueprint $table) => $table->dropColumn(['carry_due', 'carry_settled']));
        Schema::table('account_reconciliations', fn (Blueprint $table) => $table->dropColumn('figures_changed_at'));
    }
};
