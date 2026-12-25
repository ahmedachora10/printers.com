<?php

use App\Enums\InvoiceStatusEnum;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the `partially_paid` status to both invoice types — an invoice on which a deposit or a
 * payment was received but whose settlement is not complete.
 *
 * Fresh databases already carry the value: the two create migrations define the column as
 * enum(InvoiceStatusEnum::all()), so adding the case to the enum is enough. This migration widens
 * the databases created before the new case.
 */
return new class extends Migration
{
    /** @var list<string> */
    private array $tables = ['service_invoices', 'product_invoices'];

    public function up(): void
    {
        $this->applyStatuses(InvoiceStatusEnum::all());
    }

    public function down(): void
    {
        // What was partly received and not completed goes back to due — the payments themselves
        // stay in invoice_payments.
        foreach ($this->tables as $table) {
            DB::table($table)
                ->where('status', InvoiceStatusEnum::PARTIALLY_PAID->value)
                ->update(['status' => InvoiceStatusEnum::DUE->value]);
        }

        $this->applyStatuses(array_values(array_filter(
            InvoiceStatusEnum::all(),
            fn (string $status) => $status !== InvoiceStatusEnum::PARTIALLY_PAID->value,
        )));
    }

    /**
     * Rewrite the status column so it accepts exactly the given values. MySQL
     * takes a native ENUM redefinition; SQLite stores enums as a varchar with a
     * CHECK constraint, so the column is rebuilt through Laravel's change().
     *
     * @param  list<string>  $statuses
     */
    private function applyStatuses(array $statuses): void
    {
        $driver = Schema::getConnection()->getDriverName();

        foreach ($this->tables as $table) {
            if ($driver === 'sqlite') {
                Schema::table($table, function (Blueprint $blueprint) use ($statuses) {
                    $blueprint->enum('status', $statuses)->change();
                });

                continue;
            }

            $values = implode(', ', array_map(fn (string $s) => "'{$s}'", $statuses));
            DB::statement("ALTER TABLE `{$table}` MODIFY `status` ENUM({$values}) NOT NULL");
        }
    }
};
