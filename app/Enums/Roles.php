<?php

namespace App\Enums;

enum Roles: string
{
    case SUPER_ADMIN = 'super-admin';
    case BRANCH_ADMIN = 'branch-admin';
    case AUDITOR = 'auditor';
    case ACCOUNTANT = 'accountant';
    case PRODUCTS_MANAGER = 'products-manager';
    case EMPLOYEE = 'employee';
    case AGENT = 'agent';

    public function label(): string
    {
        return match ($this) {
            self::SUPER_ADMIN => 'مدير عام',
            self::BRANCH_ADMIN => 'مدير فرع',
            self::AUDITOR => 'مراجع الحسابات',
            self::ACCOUNTANT => 'محاسب',
            self::PRODUCTS_MANAGER => 'مسؤول المنتجات',
            self::EMPLOYEE => 'موظف',
            self::AGENT => 'مندوب',
        };
    }

    /** @return array<int, string> */
    public static function all(): array
    {
        return array_map(fn ($case) => $case->value, self::cases());
    }

    public function isSuperAdmin(): bool
    {
        return $this === self::SUPER_ADMIN;
    }

    public function isBranchAdmin(): bool
    {
        return $this === self::BRANCH_ADMIN;
    }

    public function isAuditor(): bool
    {
        return $this === self::AUDITOR;
    }

    public function isAccountant(): bool
    {
        return $this === self::ACCOUNTANT;
    }

    public function isProductsManager(): bool
    {
        return $this === self::PRODUCTS_MANAGER;
    }

    public function isEmployee(): bool
    {
        return $this === self::EMPLOYEE;
    }

    public function isAgent(): bool
    {
        return $this === self::AGENT;
    }

    /**
     * The reviewers who see internal costs (materials) on every invoice in their scope — Tasks
     * 94/125/173.
     */
    public function seesInternalCosts(): bool
    {
        return $this->isSuperAdmin() || $this->isBranchAdmin() || $this->isAccountant() || $this->isAuditor();
    }

    /**
     * Who gets the commission column in the invoice list (Task 293): the managers, and the employee,
     * whose list holds their own invoices alone. Never the accountant or the auditor.
     */
    public function seesListedCommission(): bool
    {
        return $this->isSuperAdmin() || $this->isBranchAdmin() || $this->isEmployee();
    }
}
