<?php

namespace App\Actions\Loyalty;

use App\Enums\CustomerTypeEnum;
use App\Enums\InvoiceStatusEnum;
use App\Enums\LoyaltyTransactionTypeEnum;
use App\Models\Customer;
use App\Models\CustomerBranch;
use App\Models\LoyaltyConfig;
use App\Models\LoyaltyTransaction;
use App\Models\ProductInvoice;
use App\Models\ServiceInvoice;
use Illuminate\Support\Facades\DB;

class EarnLoyaltyPointsAction
{
    /**
     * Credit loyalty points for a paid invoice. Points are earned only on
     * Paid invoices for individual, non-agent-linked customers (business rule).
     * Writes an immutable earn transaction, bumps the balance and cumulative
     * spend, and re-derives the tier from that spend — up or down. Points are
     * measured net of VAT, cumulative spend gross of it.
     *
     * Safe to call standalone (future due→paid transition) or nested inside an
     * invoice-creation transaction. Returns null when no points were earned.
     */
    public function handle(ProductInvoice|ServiceInvoice $invoice): ?LoyaltyTransaction
    {
        if ($invoice->status !== InvoiceStatusEnum::PAID || $invoice->customer_id === null) {
            return null;
        }

        // B2B sales (agent-linked customer or an agent on the invoice) are
        // settled via rebate/discount, never loyalty points.
        if (self::hasAgent($invoice)) {
            return null;
        }

        return DB::transaction(function () use ($invoice) {
            // Points, spend and tier belong to the customer's account in the invoice's branch.
            $account = CustomerBranch::lockFor($invoice->customer_id, (int) $invoice->branch_id);

            if (! $account
                || $account->customer->customer_type !== CustomerTypeEnum::Individual
                || $account->agent_id !== null
            ) {
                return null;
            }

            $config = LoyaltyConfig::forBranch($invoice->branch_id);

            if (! $config->is_active) {
                return null;
            }

            // Points are based on the invoice value net of VAT: the customer does not earn on tax
            // that goes to the state, the same rule that governs every percentage commission in the
            // system.
            //
            // Task 93: and net of the delivery fee too — shipping money is a driver's wage, not a
            // sale to reward. An invoice without shipping reads the same figure it always did.
            $earned = (int) floor($invoice->salesNetAmount() * (float) $config->earning_rate);

            if ($earned <= 0) {
                return null;
            }

            // Cumulative spend, however, is based on the amount **including VAT**: the user reads
            // the tier thresholds in the settings as the amount the customer pays on the invoice,
            // so whoever paid 500 has reached the 500 threshold. The two measures differ on
            // purpose.
            //
            // Task 93: the delivery fee stays out of it — the tier measures what the customer
            // bought from the center, not what they paid a driver to bring it.
            $newSpend = (float) $account->cumulative_spend
                + round((float) $invoice->total_amount - $invoice->shippingFee(), 2);

            $account->update([
                'points_balance' => $account->points_balance + $earned,
                'cumulative_spend' => $newSpend,
                'tier' => $config->tierForSpend($newSpend),
            ]);

            return $account->record([
                'invoice_id' => $invoice->id,
                'invoice_type' => $invoice->getMorphClass(),
                'type' => LoyaltyTransactionTypeEnum::Earn,
                'points' => $earned,
            ]);
        });
    }

    /**
     * Is this invoice a B2B (agent) sale? The two invoice types carry their
     * agents differently: a service invoice may have several, held on the
     * service_invoice_agent pivot (the scalar agent_id was dropped from
     * service_invoices), while a product invoice keeps a single agent_id
     * column. Reading agent_id off a service invoice silently yields null, so
     * the type must be branched on explicitly.
     */
    public static function hasAgent(ProductInvoice|ServiceInvoice $invoice): bool
    {
        return $invoice instanceof ServiceInvoice
            ? $invoice->agents()->exists()
            : $invoice->agent_id !== null;
    }
}
