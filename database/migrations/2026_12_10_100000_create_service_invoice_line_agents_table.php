<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 251 — more than one commission owner per line. The four agent_* columns on
 * service_invoice_lines (one agent) move to rows in this table, a row per agent, and are then
 * dropped: a single source of truth. The quotation snapshots (quotations.data) turn into the same
 * shape. The aggregation in service_invoice_agent.line_commission_amount does not change.
 */
return new class extends Migration
{
    private const OLD = ['agent_id', 'agent_commission_type', 'agent_commission_value', 'agent_commission_amount'];

    public function up(): void
    {
        // An earlier run that failed midway on MySQL (DDL without transactions) leaves the table
        // behind — and the source columns are still intact, so it is redone from scratch.
        Schema::dropIfExists('service_invoice_line_agents');

        Schema::create('service_invoice_line_agents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_invoice_line_id')->constrained('service_invoice_lines')->cascadeOnDelete();
            $table->foreignId('agent_id')->constrained('users');
            $table->string('commission_type', 20);
            $table->decimal('commission_value', 12, 2);
            $table->decimal('commission_amount', 12, 2)->default(0);
            $table->timestamps();

            // The automatic name is 67 characters, over MySQL's limit (64).
            $table->unique(['service_invoice_line_id', 'agent_id'], 'service_invoice_line_agents_line_agent_unique');
        });

        DB::table('service_invoice_line_agents')->insertUsing(
            ['service_invoice_line_id', 'agent_id', 'commission_type', 'commission_value', 'commission_amount', 'created_at', 'updated_at'],
            DB::table('service_invoice_lines')
                ->whereNotNull('agent_id')
                ->select('id', 'agent_id', DB::raw("COALESCE(agent_commission_type, 'percentage')"), DB::raw('COALESCE(agent_commission_value, 0)'), 'agent_commission_amount', 'created_at', 'updated_at'),
        );

        $this->rewriteQuotations(function (array $line) {
            $agents = ($line['agent_id'] ?? null) ? [[
                'agent_id' => (int) $line['agent_id'],
                'commission_type' => $line['agent_commission_type'] ?? 'percentage',
                'commission_value' => (float) ($line['agent_commission_value'] ?? 0),
                'commission_amount' => (float) ($line['agent_commission_amount'] ?? 0),
            ]] : [];

            return [...array_diff_key($line, array_flip(self::OLD)), 'agents' => $agents];
        });

        $sqlite = Schema::getConnection()->getDriverName() === 'sqlite';

        Schema::table('service_invoice_lines', function (Blueprint $table) use ($sqlite) {
            if (! $sqlite) {
                $table->dropForeign(['agent_id']);
            }
            $table->dropIndex(['agent_id']);
            $table->dropColumn(self::OLD);
        });
    }

    public function down(): void
    {
        Schema::table('service_invoice_lines', function (Blueprint $table) {
            $table->unsignedBigInteger('agent_id')->nullable()->index()->after('tier_applied');
            $table->string('agent_commission_type', 20)->nullable()->after('agent_id');
            $table->decimal('agent_commission_value', 12, 2)->nullable()->after('agent_commission_type');
            $table->decimal('agent_commission_amount', 12, 2)->default(0)->after('agent_commission_value');
        });

        // The old line holds one agent: the first of them comes back, and the rest are lost.
        foreach (DB::table('service_invoice_line_agents')->orderBy('id')->get()->unique('service_invoice_line_id') as $row) {
            DB::table('service_invoice_lines')->where('id', $row->service_invoice_line_id)->update([
                'agent_id' => $row->agent_id,
                'agent_commission_type' => $row->commission_type,
                'agent_commission_value' => $row->commission_value,
                'agent_commission_amount' => $row->commission_amount,
            ]);
        }

        $this->rewriteQuotations(function (array $line) {
            $first = $line['agents'][0] ?? null;

            return [
                ...array_diff_key($line, ['agents' => true]),
                'agent_id' => $first['agent_id'] ?? null,
                'agent_commission_type' => $first['commission_type'] ?? null,
                'agent_commission_value' => $first['commission_value'] ?? null,
                'agent_commission_amount' => $first['commission_amount'] ?? 0,
            ];
        });

        Schema::dropIfExists('service_invoice_line_agents');
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $map */
    private function rewriteQuotations(callable $map): void
    {
        DB::table('quotations')->where('type', 'service')->orderBy('id')->each(function ($quotation) use ($map) {
            $data = json_decode($quotation->data, true);
            $data['lines'] = array_map($map, $data['lines'] ?? []);

            DB::table('quotations')->where('id', $quotation->id)->update(['data' => json_encode($data, JSON_UNESCAPED_UNICODE)]);
        });
    }
};
