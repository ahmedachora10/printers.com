<?php

use App\Enums\LoyaltyTransactionTypeEnum;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * يضيف النوع `refund_reversal` — حركات النقاط التي يكتبها تعديل مرتجعٍ أو
 * التراجع عنه. القواعد الجديدة تحمله من هجرة الإنشاء (enum(...::all()))؛ هذه
 * توسّع القواعد القائمة، على منوال هجرة `partially_paid`.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->applyTypes(LoyaltyTransactionTypeEnum::all());
    }

    public function down(): void
    {
        DB::table('loyalty_transactions')
            ->where('type', LoyaltyTransactionTypeEnum::RefundReversal->value)
            ->update(['type' => LoyaltyTransactionTypeEnum::ManualAdjust->value]);

        $this->applyTypes(array_values(array_diff(
            LoyaltyTransactionTypeEnum::all(),
            [LoyaltyTransactionTypeEnum::RefundReversal->value],
        )));
    }

    /** @param  list<string>  $types */
    private function applyTypes(array $types): void
    {
        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            Schema::table('loyalty_transactions', fn (Blueprint $table) => $table->enum('type', $types)->change());

            return;
        }

        $values = implode(', ', array_map(fn (string $t) => "'{$t}'", $types));
        DB::statement("ALTER TABLE `loyalty_transactions` MODIFY `type` ENUM({$values}) NOT NULL");
    }
};
