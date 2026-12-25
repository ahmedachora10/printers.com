<?php

namespace App\Enums;

/**
 * Task 110 — where the expense was paid from. Only cash is subtracted from "remaining cash" in the
 * sales report; a transfer is a real company expense that does not touch the cashier's drawer.
 *
 * It is not `payment_method_id`: payment methods collect from the customer, and the client
 * specified two options.
 */
enum ExpenseSourceEnum: string
{
    case CashDrawer = 'cash_drawer';
    case CompanyTransfer = 'company_transfer';

    public function label(): string
    {
        return match ($this) {
            self::CashDrawer => 'نقد من الكاشير',
            self::CompanyTransfer => 'تحويل بنكي من حساب الشركة',
        };
    }
}
