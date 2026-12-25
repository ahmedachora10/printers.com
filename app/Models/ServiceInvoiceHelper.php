<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * An employee who helped with a service invoice. Their commission row in commission_ledger points
 * to them with invoice_line_type = this class, as the invoice owner's row points to its line.
 */
class ServiceInvoiceHelper extends Model
{
    protected $fillable = [
        'service_invoice_id',
        'user_id',
        'branch_service_id',
        'service_name',
        'share_type',
        'share_value',
        'share_net',
        'commission_pct',
        'commission_amount',
        'is_tahazir',
    ];

    protected $casts = [
        'share_value' => 'decimal:2',
        'share_net' => 'decimal:2',
        'commission_pct' => 'decimal:2',
        'commission_amount' => 'decimal:2',
        'is_tahazir' => 'boolean',
    ];

    /**
     * Task 204 — whom each service invoice's sales are attributed to, and with what share: a row
     * per helper with their share (share_net with VAT added back ÷ the total), and a row for the
     * invoice owner with the rest. The shares of an invoice always sum to 1, so summing the rows
     * without an employee filter gives back the company total itself without duplication.
     *
     * Columns: invoice_id, user_id, factor. 1.0 and 100.0: SQLite divides integers as integer
     * division.
     */
    public static function salesShares(): Builder
    {
        $helpers = DB::table('service_invoice_helpers as h')
            ->join('service_invoices as i', 'i.id', '=', 'h.service_invoice_id')
            ->select([
                'h.service_invoice_id as invoice_id',
                'h.user_id',
                DB::raw('COALESCE(ROUND(h.share_net * (1 + i.vat_pct / 100.0), 2) * 1.0 / NULLIF(i.total_amount, 0), 0) as factor'),
            ]);

        $owners = DB::table('service_invoices as i')
            ->leftJoinSub(
                DB::query()->fromSub($helpers, 'hs')->groupBy('hs.invoice_id')->select('hs.invoice_id', DB::raw('SUM(hs.factor) as shared')),
                's', 's.invoice_id', '=', 'i.id',
            )
            ->select(['i.id as invoice_id', 'i.user_id', DB::raw('1 - COALESCE(s.shared, 0) as factor')]);

        return $owners->unionAll($helpers);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
