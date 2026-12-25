<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One customer belongs to one branch or more. The identity (name, mobile, email, type, company, tax
 * number) stays on customers, and what is specific to each branch (points, spend, tier, credit
 * limit, agent, notes, active state) moves to their account in customer_branch.
 *
 * Data first: an account for each live row from its branch, then rows with the same mobile (the
 * branch copies PR #139 made) are merged into one customer, followed by their invoices, movements
 * and addresses, and then the moved columns are dropped. There is no going back: take a backup
 * before deploying.
 */
return new class extends Migration
{
    /** The columns that move from customers to the branch account. */
    private const ACCOUNT_COLUMNS = ['points_balance', 'cumulative_spend', 'tier', 'credit_limit', 'agent_id', 'notes', 'is_active'];

    private const IDENTITY_COLUMNS = ['full_name', 'email', 'customer_type', 'company_name', 'tax_number'];

    public function up(): void
    {
        $sqlite = Schema::getConnection()->getDriverName() === 'sqlite';

        Schema::create('customer_branch', function (Blueprint $table) use ($sqlite) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->integer('points_balance')->default(0);
            $table->decimal('cumulative_spend', 12, 2)->default(0);
            $table->string('tier', 20)->default('none');
            $table->decimal('credit_limit', 12, 2)->nullable();
            $table->unsignedBigInteger('agent_id')->nullable()->index();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['customer_id', 'branch_id']);
            $table->index('branch_id');

            if (! $sqlite) {
                $table->foreign('agent_id')->references('id')->on('users')->nullOnDelete();
            }
        });

        foreach (['loyalty_transactions', 'customer_addresses'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->foreignId('branch_id')->nullable()->constrained()->cascadeOnDelete());
        }

        DB::transaction(function () {
            $this->backfill();
            $this->mergeSamePhone();
        });

        Schema::table('customers', function (Blueprint $table) use ($sqlite) {
            $table->dropForeign(['branch_id']);

            if (! $sqlite) {
                $table->dropForeign(['agent_id']);
            }
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->dropUnique('customers_phone_branch_unique');
            $table->dropIndex('customers_branch_active_name_index');
            $table->dropIndex(['agent_id']);
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['branch_id', ...self::ACCOUNT_COLUMNS]);
            $table->unique('phone');
        });
    }

    /**
     * An account for each live customer in their branch; a deleted one has none (detached from its
     * branch).
     */
    private function backfill(): void
    {
        DB::table('customers')->whereNull('deleted_at')->orderBy('id')
            ->chunkById(500, fn (Collection $rows) => DB::table('customer_branch')->insert($rows->map(fn ($row) => [
                'customer_id' => $row->id,
                'branch_id' => $row->branch_id,
                ...collect($row)->only(self::ACCOUNT_COLUMNS)->all(),
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ])->all()));

        foreach (['loyalty_transactions', 'customer_addresses'] as $table) {
            DB::table($table)->update([
                'branch_id' => DB::raw("(select branch_id from customers where customers.id = {$table}.customer_id)"),
            ]);
        }
    }

    /**
     * Rows with the same mobile are one customer. The one kept: a live one first, then a name other
     * than the walk-in customer's, then the most recently edited. Rows with the same mobile are in
     * different branches (the old index), so their accounts do not collide.
     */
    private function mergeSamePhone(): void
    {
        DB::table('customers')
            ->whereIn('phone', DB::table('customers')->select('phone')->groupBy('phone')->havingRaw('count(*) > 1'))
            ->get(['id', 'phone', 'deleted_at', 'updated_at', ...self::IDENTITY_COLUMNS])
            ->groupBy('phone')
            ->each(function (Collection $group) {
                $sorted = $group->sortByDesc(fn ($c) => [$c->deleted_at === null, $c->full_name !== 'عميل عابر', (string) $c->updated_at]);
                $keep = $sorted->first();
                $others = $sorted->slice(1)->pluck('id')->all();

                foreach (['product_invoices', 'service_invoices', 'quotations', 'loyalty_transactions', 'customer_addresses', 'customer_branch'] as $table) {
                    DB::table($table)->whereIn('customer_id', $others)->update(['customer_id' => $keep->id]);
                }

                DB::table('activity_log')->where('subject_type', 'App\\Models\\Customer')
                    ->whereIn('subject_id', $others)->update(['subject_id' => $keep->id]);

                // Blanks in the kept one's identity are filled from their other rows, and nothing
                // recorded is overwritten.
                $filled = collect(self::IDENTITY_COLUMNS)
                    ->filter(fn ($column) => $keep->{$column} === null)
                    ->mapWithKeys(fn ($column) => [$column => $sorted->pluck($column)->filter()->first()])
                    ->filter();

                if ($filled->isNotEmpty()) {
                    DB::table('customers')->where('id', $keep->id)->update($filled->all());
                }

                DB::table('customers')->whereIn('id', $others)->delete();
            });
    }
};
