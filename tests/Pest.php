<?php

use App\Actions\Agent\SyncAgentCommissionAction;
use App\Models\Customer;
use App\Models\CustomerBranch;
use App\Models\DeductionReason;
use App\Models\InvoiceReturnRequest;
use App\Models\PaymentMethod;
use App\Models\ProductInvoice;
use App\Models\ServiceInvoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * Set the terms an agent works on inside one branch.
 *
 * An agent may be linked to several branches on different terms, so the rate and mode live on the
 * `agent_branch` link — `agent_profiles` only holds the defaults an operator sees pre-filled. Every
 * calculator reads the link, so this is what a test must set to control an invoice's agent discount
 * or rebate.
 *
 * @param  array<string, mixed>  $terms  discount_mode / discount_type / rate
 */
function setAgentBranchTerms(User $agent, int $branchId, array $terms): void
{
    $agent->agentBranches()->syncWithoutDetaching([
        $branchId => [
            'discount_mode' => $terms['discount_mode'] ?? $agent->agentProfile->discount_mode->value,
            'discount_type' => $terms['discount_type'] ?? $agent->agentProfile->discount_type->value,
            'rate' => $terms['rate'] ?? $agent->agentProfile->rate,
            // Task 69: subtracting the line's materials from the percentage commission's base. The
            // default is false.
            'deduct_materials' => $terms['deduct_materials'] ?? false,
        ],
    ]);

    $agent->unsetRelation('agentBranches');
}

/**
 * The id of a payment method the branch may use, creating a shared global one the first time it is
 * asked for.
 *
 * The payment method became mandatory on every invoice when creating and editing, so every POS
 * payload needs a method id. Most tests are not concerned with the method itself, so this is enough
 * for them:
 *
 *     'payment_method_id' => paymentMethodId(),
 */
function paymentMethodId(?int $branchId = null): int
{
    $method = PaymentMethod::query()
        ->where('is_active', true)
        ->when($branchId !== null, fn ($query) => $query->visibleToBranch($branchId))
        ->first() ?? PaymentMethod::factory()->create(['name' => 'نقد اختبارات']);

    return (int) $method->id;
}

/**
 * Give a service invoice a usable payment method, then return it.
 *
 * Task 59: an invoice without a payment method can no longer be approved. Tests concerned with
 * commission, points or refunds are not concerned with the payment method, so they wrap the invoice
 * in this function before the approval route instead of repeating the method's creation in every
 * file:
 *
 *     ->patch(route('invoices.service.pay', payable($invoice)))
 *
 * The first method the invoice's branch sees is picked (general or its own), and a general method
 * is created if there is none yet.
 */
function payable(ServiceInvoice $invoice): ServiceInvoice
{
    if ($invoice->payment_method_id !== null) {
        return $invoice;
    }

    $method = PaymentMethod::query()
        ->where('is_active', true)
        ->visibleToBranch($invoice->branch_id)
        ->first() ?? PaymentMethod::factory()->create(['name' => 'نقد اختبارات']);

    $invoice->forceFill(['payment_method_id' => $method->id])->save();

    return $invoice->refresh();
}

/**
 * Task 135 — the employee returning their invoice. When money was collected on it they only raise a
 * request, so this function completes its cycle: the branch manager (the branch owner) approves it
 * with a refund method from the branch's methods. It returns the approval response — or the
 * employee's response when no request was raised — and the employee is the acting user again
 * afterwards.
 */
function returnServiceInvoice(ServiceInvoice $invoice, array $data = []): TestResponse
{
    $employee = User::findOrFail($invoice->user_id);
    $response = test()->actingAs($employee)->post(route('pos.service.return', $invoice), $data);

    $request = InvoiceReturnRequest::query()
        ->where('service_invoice_id', $invoice->id)
        ->where('status', 'pending')
        ->first();

    if ($request !== null) {
        $response = test()->actingAs($invoice->branch->owner)
            ->post(route('refunds.requests.approve', $request), ['payment_method_id' => paymentMethodId($invoice->branch_id)]);
        test()->actingAs($employee);
    }

    return $response;
}

/**
 * Task 217 — an invoice the test created directly (without the actions) has its agent ledger
 * written as the actions write it, on its settlement date. The old "paid out" stamp the test puts
 * on the agent's row or the invoice moves to its entries — which is what the code reads now.
 */
function syncAgentLedger(ProductInvoice|ServiceInvoice $invoice): void
{
    app(SyncAgentCommissionAction::class)->handle($invoice, $invoice->paid_at ?? now());

    $stamps = $invoice instanceof ServiceInvoice
        ? $invoice->invoiceAgents()->whereNotNull('agent_payment_id')->pluck('agent_payment_id', 'agent_id')
        : collect($invoice->agent_payment_id ? [$invoice->agent_id => $invoice->agent_payment_id] : []);

    foreach ($stamps as $agentId => $paymentId) {
        $invoice->agentCommissionEntries()->where('agent_id', $agentId)->update(['agent_payment_id' => $paymentId]);
    }
}

/**
 * The customer's account in their branch — their points, tier, spend, credit and agent
 * (customer_branch), read from the database. Without a branch: their only account.
 */
function account(Customer $customer, ?int $branchId = null): CustomerBranch
{
    return $customer->accounts()->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->sole();
}

/** Task 253: the id of the deduction reason by its name — the migration seeds the original four. */
function deductionReasonId(string $name): int
{
    return (int) DeductionReason::where('name', $name)->value('id');
}
