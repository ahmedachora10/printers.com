<?php

namespace App\Enums;

/**
 * Task 312 — what the super admin may grant each products manager, on top of the products screen
 * itself (their answer: "set by the super admin, as it may change over time"). The values are
 * Laratrust permission names, given to the user and not to the role.
 */
enum ProductPermissionEnum: string
{
    case CATEGORIES = 'manage-product-categories';
    case ADJUST_STOCK = 'adjust-stock';
    case TRANSFER = 'transfer-stock';
    case PURCHASING = 'manage-purchasing';
    case RECONCILE = 'run-stock-reconciliation';
    case COSTS = 'view-product-costs';

    public function label(): string
    {
        return match ($this) {
            self::CATEGORIES => 'فئات المنتجات',
            self::ADJUST_STOCK => 'تعديل الكميات والتالف',
            self::TRANSFER => 'النقل بين الفروع',
            self::PURCHASING => 'الموردون وأوامر الشراء (تظهر فيها أسعار الشراء)',
            self::RECONCILE => 'جرد المخزون',
            self::COSTS => 'رؤية التكلفة والربح',
        };
    }
}
