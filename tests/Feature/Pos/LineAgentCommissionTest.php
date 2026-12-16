<?php

use App\Enums\Roles;
use App\Models\Agent;
use App\Models\AgentService;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\CommissionLedger;
use App\Models\ServiceInvoice;
use App\Models\ServiceTemplate;
use App\Models\User;
use App\Models\UserService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** A branch service for line-commission scenarios (unit or sqm priced). */
function commissionService(array $attrs = []): BranchService
{
    $template = ServiceTemplate::factory()->create();

    BranchService::create(array_merge([
        'branch_id' => test()->branch->id,
        'service_template_id' => $template->id,
        'base_commission_pct' => 10,
        'max_discount_pct' => 0,
        'is_active' => true,
    ], $attrs));

    return BranchService::where('branch_id', test()->branch->id)
        ->where('service_template_id', $template->id)
        ->firstOrFail();
}

/** The default 3 × 10 line carrying the given commission-owner terms. */
function lineWithAgent(array $agentAttrs, array $lineAttrs = []): array
{
    return [
        'status' => 'due',
        'payment_method_id' => paymentMethodId(),
        'lines' => [array_merge([
            'branch_service_id' => test()->service->id,
            'qty' => 3,
            'unit_price' => 10,
            'discount_pct' => 0,
        ], $agentAttrs, $lineAttrs)],
    ];
}

describe('Per-line agent commission (صاحب العمولة)', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branch = Branch::factory()->create(['vat_rate_override' => 15.00]);

        $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->employee->addRole(Roles::EMPLOYEE->value);
        $this->actingAs($this->employee);

        $this->branchAdmin = User::factory()->create();
        $this->branchAdmin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch->update(['owner_id' => $this->branchAdmin->id]);

        $this->service = commissionService();
        UserService::create([
            'user_id' => $this->employee->id,
            'branch_service_id' => $this->service->id,
            'commission_override_pct' => 10,
        ]);

        $this->agent = Agent::factory()->create(['branch_id' => $this->branch->id]);
        setAgentBranchTerms($this->agent, $this->branch->id, ['discount_mode' => 'rebate', 'rate' => 10]);
    });

    it('computes a percentage commission on the line subtotal, without touching the total', function () {
        $this->post(route('pos.service.store'), lineWithAgent([
            'agents' => [['agent_id' => $this->agent->id, 'commission_type' => 'percentage', 'commission_value' => 10]],
        ]))->assertRedirect(route('pos.service.create'));

        $invoice = ServiceInvoice::firstOrFail();
        $line = $invoice->lines->firstOrFail();
        $pivot = $invoice->invoiceAgents()->firstOrFail();

        // Line subtotal 30, net of VAT 26.09 → 10% = 2.61. السعر شامل الضريبة
        // فالإجمالي يبقى 30، والصف المحوري بلا خصم ولا ريبيت على مستوى الفاتورة.
        expect((float) $line->lineAgents->first()->commission_amount)->toBe(2.61)
            ->and($line->lineAgents->first()->agent_id)->toBe($this->agent->id)
            ->and($line->lineAgents->first()->commission_type->value)->toBe('percentage')
            ->and((float) $invoice->total_amount)->toBe(30.00)
            ->and((float) $invoice->agent_discount)->toBe(0.00)
            ->and($pivot->agent_id)->toBe($this->agent->id)
            ->and((float) $pivot->discount_amount)->toBe(0.00)
            ->and((float) $pivot->rebate_amount)->toBe(0.00)
            ->and((float) $pivot->line_commission_amount)->toBe(2.61);
    });

    it('multiplies a fixed commission by the quantity', function () {
        $this->post(route('pos.service.store'), lineWithAgent([
            'agents' => [['agent_id' => $this->agent->id, 'commission_type' => 'fixed', 'commission_value' => 7]],
        ]));

        // 7 ر.س × 3 قطع = 21.00
        $invoice = ServiceInvoice::firstOrFail();
        expect((float) $invoice->lines->first()->lineAgents->first()->commission_amount)->toBe(21.00)
            ->and((float) $invoice->invoiceAgents()->first()->line_commission_amount)->toBe(21.00);
    });

    it('computes a per-sqm commission from the dimensions', function () {
        $sqm = commissionService([
            'pricing_type' => 'sqm',
            'price_per_sqm' => 100,
            'agent_commission_per_sqm' => 5,
        ]);

        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [[
                'branch_service_id' => $sqm->id,
                'qty' => 2,
                'unit_price' => 0,
                'discount_pct' => 0,
                'width_cm' => 100,
                'height_cm' => 70,
                'agents' => [['agent_id' => $this->agent->id, 'commission_type' => 'per_sqm', 'commission_value' => 5]],
            ]],
        ]);

        // 2 قطع × 0.7 م² × 5 = 7.00
        $invoice = ServiceInvoice::firstOrFail();
        expect((float) $invoice->lines->first()->lineAgents->first()->commission_amount)->toBe(7.00)
            ->and((float) $invoice->invoiceAgents()->first()->line_commission_amount)->toBe(7.00);
    });

    it('leaves the materials cost out of the commission base by default', function () {
        // The client's worked example: 100 gross at 15% VAT is 86.96 net, and
        // 10% of that is 8.70 — the figure the screenshot shows today.
        $service = commissionService(['has_materials' => true, 'materials_cost' => 10]);

        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [[
                'branch_service_id' => $service->id,
                'qty' => 1,
                'unit_price' => 100,
                'discount_pct' => 0,
                'agents' => [['agent_id' => $this->agent->id, 'commission_type' => 'percentage', 'commission_value' => 10]],
            ]],
        ])->assertRedirect();

        $line = ServiceInvoice::firstOrFail()->lines->firstOrFail();

        expect((float) $line->materials_total)->toBe(10.00)
            ->and((float) $line->lineAgents->first()->commission_amount)->toBe(8.70);
    });

    it('takes the materials cost off the base when the branch terms say so', function () {
        // Same line, same rate — but this branch deducts materials from the
        // owner's base the way تاسك 7 already does to the employee's:
        // (86.96 − 10) × 10% = 7.70.
        setAgentBranchTerms($this->agent, $this->branch->id, [
            'discount_mode' => 'rebate',
            'rate' => 10,
            'deduct_materials' => true,
        ]);

        $service = commissionService(['has_materials' => true, 'materials_cost' => 10]);

        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [[
                'branch_service_id' => $service->id,
                'qty' => 1,
                'unit_price' => 100,
                'discount_pct' => 0,
                'agents' => [['agent_id' => $this->agent->id, 'commission_type' => 'percentage', 'commission_value' => 10]],
            ]],
        ])->assertRedirect();

        expect((float) ServiceInvoice::firstOrFail()->lines->firstOrFail()->lineAgents->first()->commission_amount)->toBe(7.70);
    });

    it('leaves a fixed commission untouched by the deduction option', function () {
        setAgentBranchTerms($this->agent, $this->branch->id, [
            'discount_mode' => 'rebate',
            'rate' => 10,
            'deduct_materials' => true,
        ]);

        $service = commissionService(['has_materials' => true, 'materials_cost' => 10]);

        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [[
                'branch_service_id' => $service->id,
                'qty' => 3,
                'unit_price' => 100,
                'discount_pct' => 0,
                'agents' => [['agent_id' => $this->agent->id, 'commission_type' => 'fixed', 'commission_value' => 7]],
            ]],
        ])->assertRedirect();

        // An agreed SAR amount per piece is not a share of a base, so there is
        // nothing for the materials to come out of: 7 × 3 = 21.00.
        expect((float) ServiceInvoice::firstOrFail()->lines->firstOrFail()->lineAgents->first()->commission_amount)->toBe(21.00);
    });

    it('floors the commission at zero when the materials cost more than the line', function () {
        setAgentBranchTerms($this->agent, $this->branch->id, [
            'discount_mode' => 'rebate',
            'rate' => 10,
            'deduct_materials' => true,
        ]);

        $service = commissionService(['has_materials' => true, 'materials_cost' => 200]);

        // Raised by the branch admin: تاسك 65 bars an employee from selling
        // below the materials cost at all, so only a manager can produce a
        // line where the materials outrun the line's own net.
        $this->actingAs($this->branchAdmin)->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [[
                'branch_service_id' => $service->id,
                'qty' => 1,
                'unit_price' => 100,
                'discount_pct' => 0,
                'agents' => [['agent_id' => $this->agent->id, 'commission_type' => 'percentage', 'commission_value' => 10]],
            ]],
        ])->assertRedirect();

        // 200 of materials against 86.96 net earns no commission — never a
        // negative one.
        expect((float) ServiceInvoice::firstOrFail()->lines->firstOrFail()->lineAgents->first()->commission_amount)->toBe(0.00);
    });

    it('rejects a per-sqm commission on a unit-priced service', function () {
        $this->post(route('pos.service.store'), lineWithAgent([
            'agents' => [['agent_id' => $this->agent->id, 'commission_type' => 'per_sqm', 'commission_value' => 5]],
        ]))->assertSessionHasErrors('lines');

        expect(ServiceInvoice::count())->toBe(0);
    });

    it('requires the commission type and value when an agent is picked', function () {
        $this->post(route('pos.service.store'), lineWithAgent([
            'agents' => [['agent_id' => $this->agent->id]],
        ]))->assertSessionHasErrors(['lines.0.agents.0.commission_type', 'lines.0.agents.0.commission_value']);
    });

    it('rejects a line agent from another branch', function () {
        $other = Agent::factory()->create(['branch_id' => Branch::factory()->create()->id]);

        $this->post(route('pos.service.store'), lineWithAgent([
            'agents' => [['agent_id' => $other->id, 'commission_type' => 'percentage', 'commission_value' => 10]],
        ]))->assertSessionHasErrors('lines');

        expect(ServiceInvoice::count())->toBe(0);
    });

    it('merges an invoice-level rebate and line commissions onto one pivot row', function () {
        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'agent_ids' => [$this->agent->id],
            'lines' => [[
                'branch_service_id' => $this->service->id,
                'qty' => 3,
                'unit_price' => 10,
                'discount_pct' => 0,
                'agents' => [['agent_id' => $this->agent->id, 'commission_type' => 'percentage', 'commission_value' => 10]],
            ]],
        ]);

        $invoice = ServiceInvoice::firstOrFail();

        // One row for the agent. Both are earned net of VAT (26.09): rebate
        // 10% = 2.61 plus line commission 10% = 2.61.
        expect($invoice->invoiceAgents()->count())->toBe(1);

        $pivot = $invoice->invoiceAgents()->firstOrFail();
        expect((float) $pivot->rebate_amount)->toBe(2.61)
            ->and((float) $pivot->line_commission_amount)->toBe(2.61);
    });

    it('earns a percentage line commission on the value net of VAT', function () {
        // The client's worked example applied to a commission owner:
        // 100 / 1.15 = 86.96, at 50% = 43.48 — not 50.00 on the gross.
        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [[
                'branch_service_id' => $this->service->id,
                'qty' => 1,
                'unit_price' => 100,
                'discount_pct' => 0,
                'agents' => [['agent_id' => $this->agent->id, 'commission_type' => 'percentage', 'commission_value' => 50]],
            ]],
        ])->assertRedirect(route('pos.service.create'));

        $invoice = ServiceInvoice::firstOrFail();

        expect((float) $invoice->lines->first()->lineAgents->first()->commission_amount)->toBe(43.48)
            ->and((float) $invoice->invoiceAgents()->first()->line_commission_amount)->toBe(43.48);
    });

    it('leaves a fixed line commission whole — there is no VAT inside a flat rate', function () {
        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [[
                'branch_service_id' => $this->service->id,
                'qty' => 3,
                'unit_price' => 100,
                'discount_pct' => 0,
                'agents' => [['agent_id' => $this->agent->id, 'commission_type' => 'fixed', 'commission_value' => 5]],
            ]],
        ]);

        // 5 SAR per piece × 3 = 15.00, untouched by the VAT division.
        expect((float) ServiceInvoice::firstOrFail()->lines->first()->lineAgents->first()->commission_amount)->toBe(15.00);
    });

    it('sums the line commissions of several lines for the same agent', function () {
        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [
                [
                    'branch_service_id' => $this->service->id,
                    'qty' => 3,
                    'unit_price' => 10,
                    'discount_pct' => 0,
                    'agents' => [['agent_id' => $this->agent->id, 'commission_type' => 'percentage', 'commission_value' => 10]],
                ],
                [
                    'branch_service_id' => $this->service->id,
                    'qty' => 1,
                    'unit_price' => 50,
                    'discount_pct' => 0,
                    'agents' => [['agent_id' => $this->agent->id, 'commission_type' => 'fixed', 'commission_value' => 20]],
                ],
            ],
        ]);

        // Percentage: 26.09 (30 net of VAT) × 10% = 2.61. Fixed: 20 × 1 = 20.00,
        // an agreed SAR figure with no VAT to strip. Total 22.61 on one pivot row.
        $invoice = ServiceInvoice::firstOrFail();
        expect($invoice->invoiceAgents()->count())->toBe(1)
            ->and((float) $invoice->invoiceAgents()->first()->line_commission_amount)->toBe(22.61);
    });

    it('leaves the employee commission and its ledger untouched', function () {
        $this->post(route('pos.service.store'), lineWithAgent([
            'agents' => [['agent_id' => $this->agent->id, 'commission_type' => 'percentage', 'commission_value' => 50]],
        ]));

        $invoice = ServiceInvoice::firstOrFail();

        $this->actingAs($this->branchAdmin)
            ->patch(route('invoices.service.pay', payable($invoice)))
            ->assertRedirect();

        // The employee still earns their own 10% of the net-of-VAT value (2.61)
        // regardless of the commission owner's share.
        expect((float) $invoice->refresh()->employee_commission)->toBe(2.61)
            ->and((float) CommissionLedger::firstOrFail()->amount)->toBe(2.61);
    });

    it('re-syncs the line commission when the invoice is edited', function () {
        $this->post(route('pos.service.store'), lineWithAgent([
            'agents' => [['agent_id' => $this->agent->id, 'commission_type' => 'percentage', 'commission_value' => 10]],
        ]));

        $invoice = ServiceInvoice::firstOrFail();
        expect((float) $invoice->invoiceAgents()->first()->line_commission_amount)->toBe(2.61);

        // The owner edits the line and removes the commission owner entirely.
        $this->put(route('pos.service.update', $invoice), [
            'payment_method_id' => paymentMethodId(),
            'lines' => [[
                'branch_service_id' => $this->service->id,
                'qty' => 3,
                'unit_price' => 10,
                'discount_pct' => 0,
            ]],
        ])->assertRedirect();

        expect($invoice->invoiceAgents()->count())->toBe(0)
            ->and($invoice->lines()->has('lineAgents')->count())->toBe(0);
    });

    // تاسك 251 — مثال العميل: أساس العمولة 100، الأول 10% والثاني 5 ثابتة ⇒ 10 + 5.
    it('gives each of several line agents their own commission on the same line base', function () {
        $second = Agent::factory()->create(['branch_id' => $this->branch->id]);
        setAgentBranchTerms($second, $this->branch->id, ['discount_mode' => 'rebate', 'rate' => 0]);

        $this->post(route('pos.service.store'), lineWithAgent([
            'agents' => [
                ['agent_id' => $this->agent->id, 'commission_type' => 'percentage', 'commission_value' => 10],
                ['agent_id' => $second->id, 'commission_type' => 'fixed', 'commission_value' => 5],
            ],
        ], ['qty' => 1, 'unit_price' => 115]))->assertRedirect();

        $invoice = ServiceInvoice::firstOrFail();
        $amounts = $invoice->lines->firstOrFail()->lineAgents->mapWithKeys(fn ($a) => [$a->agent_id => (float) $a->commission_amount]);
        $pivot = $invoice->invoiceAgents->mapWithKeys(fn ($a) => [$a->agent_id => (float) $a->line_commission_amount]);

        // 115 شاملة ⇒ 100 قبل الضريبة. والعميل يدفع 115 كما هي، وعمولة الموظف 10% من 100.
        expect($amounts->all())->toBe([$this->agent->id => 10.0, $second->id => 5.0])
            ->and($pivot->all())->toBe([$this->agent->id => 10.0, $second->id => 5.0])
            ->and((float) $invoice->total_amount)->toBe(115.00)
            ->and((float) $invoice->lines->first()->commission_amount)->toBe(10.00);

        // التعديل يحذف الثاني ⇒ صفّه يختفي من السطر ومن تجميع الفاتورة.
        $this->actingAs($this->branchAdmin)->put(route('pos.service.update', $invoice), [
            'payment_method_id' => paymentMethodId(),
            'lines' => lineWithAgent([
                'agents' => [['agent_id' => $this->agent->id, 'commission_type' => 'percentage', 'commission_value' => 10]],
            ], ['qty' => 1, 'unit_price' => 115])['lines'],
        ])->assertRedirect();

        $invoice->refresh();
        expect($invoice->lines->firstOrFail()->lineAgents->pluck('agent_id')->all())->toBe([$this->agent->id])
            ->and($invoice->invoiceAgents->pluck('agent_id')->all())->toBe([$this->agent->id]);
    });

    // تاسك 258: نقطة البيع ترسل FormData فتصل المعرّفات نصوصاً — كان map('intval') يقلب الثاني صفراً.
    it('accepts several line agents sent as strings, as the POS form data sends them', function () {
        $second = Agent::factory()->create(['branch_id' => $this->branch->id]);
        setAgentBranchTerms($second, $this->branch->id, ['discount_mode' => 'rebate', 'rate' => 0]);
        $third = Agent::factory()->create(['branch_id' => $this->branch->id]);
        setAgentBranchTerms($third, $this->branch->id, ['discount_mode' => 'rebate', 'rate' => 0]);

        $line = fn (array $agents) => [
            'branch_service_id' => (string) $this->service->id,
            'qty' => '1',
            'unit_price' => '115',
            'discount_pct' => '0',
            'agents' => $agents,
        ];
        $entry = fn (Agent $agent) => ['agent_id' => (string) $agent->id, 'commission_type' => 'percentage', 'commission_value' => '10'];

        $this->post(route('pos.service.store'), [
            'status' => 'due',
            'payment_method_id' => (string) paymentMethodId(),
            'lines' => [$line([$entry($this->agent), $entry($second)]), $line([$entry($third)])],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $lines = ServiceInvoice::firstOrFail()->lines;
        expect($lines[0]->lineAgents->pluck('agent_id')->all())->toBe([$this->agent->id, $second->id])
            ->and($lines[1]->lineAgents->pluck('agent_id')->all())->toBe([$third->id])
            ->and($lines[0]->lineAgents->pluck('commission_amount')->map(fn ($a) => (float) $a)->all())->toBe([10.0, 10.0]);
    });

    it('rejects the same agent twice on one line', function () {
        $this->post(route('pos.service.store'), lineWithAgent([
            'agents' => [
                ['agent_id' => $this->agent->id, 'commission_type' => 'percentage', 'commission_value' => 10],
                ['agent_id' => $this->agent->id, 'commission_type' => 'fixed', 'commission_value' => 5],
            ],
        ]))->assertSessionHasErrors('lines');

        expect(ServiceInvoice::count())->toBe(0);
    });

    it('seeds every line agent into the edit form', function () {
        $second = Agent::factory()->create(['branch_id' => $this->branch->id]);
        setAgentBranchTerms($second, $this->branch->id, ['discount_mode' => 'rebate', 'rate' => 0]);

        $this->post(route('pos.service.store'), lineWithAgent([
            'agents' => [
                ['agent_id' => $this->agent->id, 'commission_type' => 'percentage', 'commission_value' => 10],
                ['agent_id' => $second->id, 'commission_type' => 'fixed', 'commission_value' => 5],
            ],
        ]))->assertRedirect();

        $this->actingAs($this->branchAdmin)
            ->get(route('pos.service.edit', ServiceInvoice::firstOrFail()))
            ->assertInertia(fn ($page) => $page
                ->where('invoice.lines.0.agents', [
                    ['agentId' => $this->agent->id, 'type' => 'percentage', 'value' => 10],
                    ['agentId' => $second->id, 'type' => 'fixed', 'value' => 5],
                ]));
    });

    it('does not reopen a line-only owner as an invoice-level agent on edit', function () {
        // A discount-mode owner picked on the line only: the edit form must not
        // seed them into agentIds, or their 20% would come off the whole invoice.
        setAgentBranchTerms($this->agent, $this->branch->id, ['discount_mode' => 'discount', 'rate' => 20]);
        $invoiceLevel = Agent::factory()->create(['branch_id' => $this->branch->id]);
        setAgentBranchTerms($invoiceLevel, $this->branch->id, ['discount_mode' => 'rebate', 'rate' => 10]);

        $this->post(route('pos.service.store'), [
            ...lineWithAgent([
                'agents' => [['agent_id' => $this->agent->id, 'commission_type' => 'fixed', 'commission_value' => 20]],
            ], ['qty' => 1, 'unit_price' => 100]),
            'agent_ids' => [$invoiceLevel->id],
        ])->assertRedirect();

        $invoice = ServiceInvoice::firstOrFail();
        expect((float) $invoice->total_amount)->toBe(100.00);

        $this->get(route('pos.service.edit', $invoice))
            ->assertInertia(fn ($page) => $page->where('invoice.agentIds', [$invoiceLevel->id]));
    });

    // تاسك 153: عمولة المندوب المحدَّدة لكل خدمة.
    it('forces the admin-set agent commission on an employee, ignoring what was sent', function () {
        AgentService::create([
            'agent_id' => $this->agent->id,
            'branch_service_id' => $this->service->id,
            'commission_type' => 'fixed',
            'commission_value' => 2,
        ]);

        $this->post(route('pos.service.store'), lineWithAgent([
            'agents' => [['agent_id' => $this->agent->id, 'commission_type' => 'percentage', 'commission_value' => 90]],
        ]))->assertRedirect();

        // 2 ر.س × 3 قطع = 6 — لا 90% التي أرسلها الموظف.
        $line = ServiceInvoice::firstOrFail()->lines->firstOrFail();
        expect($line->lineAgents->first()->commission_type->value)->toBe('fixed')
            ->and((float) $line->lineAgents->first()->commission_value)->toBe(2.00)
            ->and((float) $line->lineAgents->first()->commission_amount)->toBe(6.00);
    });

    it('lets the branch admin override the admin-set agent commission', function () {
        AgentService::create([
            'agent_id' => $this->agent->id,
            'branch_service_id' => $this->service->id,
            'commission_type' => 'fixed',
            'commission_value' => 2,
        ]);

        $this->actingAs($this->branchAdmin)
            ->post(route('pos.service.store'), lineWithAgent([
                'agents' => [['agent_id' => $this->agent->id, 'commission_type' => 'fixed', 'commission_value' => 5]],
            ]))->assertRedirect();

        expect((float) ServiceInvoice::firstOrFail()->lines->firstOrFail()->lineAgents->first()->commission_amount)->toBe(15.00);
    });

    it('passes the agent terms to the POS per service', function () {
        AgentService::create([
            'agent_id' => $this->agent->id,
            'branch_service_id' => $this->service->id,
            'commission_type' => 'percentage',
            'commission_value' => 12.5,
        ]);

        $this->get(route('pos.service.create'))
            ->assertInertia(fn ($page) => $page
                ->where('services.0.agentTerms.'.$this->agent->id.'.type', 'percentage')
                ->where('services.0.agentTerms.'.$this->agent->id.'.value', 12.5));
    });

    it('saves and clears agent commissions for a branch service', function () {
        $this->actingAs($this->branchAdmin)
            ->put(route('branch-services.agent-commissions.update', $this->service), [
                'commissions' => [['agent_id' => $this->agent->id, 'commission_type' => 'percentage', 'commission_value' => 8]],
            ])->assertSessionHasNoErrors();

        expect(AgentService::firstOrFail()->commission_value)->toEqual('8.00');

        $this->actingAs($this->branchAdmin)
            ->put(route('branch-services.agent-commissions.update', $this->service), [
                'commissions' => [['agent_id' => $this->agent->id, 'commission_type' => null, 'commission_value' => null]],
            ])->assertSessionHasNoErrors();

        expect(AgentService::count())->toBe(0);
    });

    it('rejects agent commission settings from another branch admin and from employees', function () {
        $otherAdmin = User::factory()->create();
        $otherAdmin->addRole(Roles::BRANCH_ADMIN->value);
        Branch::factory()->create(['owner_id' => $otherAdmin->id]);

        $payload = ['commissions' => [['agent_id' => $this->agent->id, 'commission_type' => 'fixed', 'commission_value' => 1]]];

        $this->actingAs($otherAdmin)
            ->put(route('branch-services.agent-commissions.update', $this->service), $payload)
            ->assertForbidden();

        $this->actingAs($this->employee)
            ->put(route('branch-services.agent-commissions.update', $this->service), $payload)
            ->assertForbidden();

        expect(AgentService::count())->toBe(0);
    });

    it('refuses a per-unit agent commission on a unit-priced service', function () {
        $this->actingAs($this->branchAdmin)
            ->put(route('branch-services.agent-commissions.update', $this->service), [
                'commissions' => [['agent_id' => $this->agent->id, 'commission_type' => 'per_sqm', 'commission_value' => 3]],
            ])->assertSessionHasErrors('commissions.0.commission_type');
    });

    it('edits the agent commissions per service from the users screen, own branch only', function () {
        $otherBranch = Branch::factory()->create();
        setAgentBranchTerms($this->agent, $otherBranch->id, []);
        $foreign = BranchService::create([
            'branch_id' => $otherBranch->id,
            'service_template_id' => ServiceTemplate::factory()->create()->id,
            'base_commission_pct' => 10,
            'max_discount_pct' => 0,
            'is_active' => true,
        ]);
        AgentService::create(['agent_id' => $this->agent->id, 'branch_service_id' => $this->service->id, 'commission_type' => 'fixed', 'commission_value' => 4]);

        $this->actingAs($this->branchAdmin)
            ->getJson(route('users.agent-commissions.show', $this->agent))
            ->assertOk()
            ->assertJsonCount(1, 'agentCommissions')
            ->assertJsonPath('agentCommissions.0.type', 'fixed')
            ->assertJsonPath('agentCommissions.0.value', 4);

        $this->put(route('users.agent-commissions.update', $this->agent), [
            'commissions' => [['branch_service_id' => $this->service->id, 'commission_type' => 'percentage', 'commission_value' => 7]],
        ])->assertSessionHasNoErrors();

        expect(AgentService::sole()->commission_value)->toEqual('7.00');

        $this->put(route('users.agent-commissions.update', $this->agent), [
            'commissions' => [['branch_service_id' => $foreign->id, 'commission_type' => 'fixed', 'commission_value' => 1]],
        ])->assertSessionHasErrors('commissions.0.branch_service_id');

        $this->put(route('users.agent-commissions.update', $this->agent), [
            'commissions' => [['branch_service_id' => $this->service->id, 'commission_type' => 'per_sqm', 'commission_value' => 1]],
        ])->assertSessionHasErrors('commissions.0.commission_type');

        $this->put(route('users.agent-commissions.update', $this->agent), [
            'commissions' => [['branch_service_id' => $this->service->id, 'commission_type' => null, 'commission_value' => null]],
        ])->assertSessionHasNoErrors();

        expect(AgentService::count())->toBe(0);

        $superAdmin = User::factory()->create();
        $superAdmin->addRole(Roles::SUPER_ADMIN->value);

        $this->actingAs($superAdmin)
            ->getJson(route('users.agent-commissions.show', $this->agent))
            ->assertJsonCount(2, 'agentCommissions');
    });

    it('serves agent commissions for agents only', function () {
        $this->actingAs($this->branchAdmin)
            ->getJson(route('users.agent-commissions.show', $this->employee))
            ->assertNotFound();
    });
});
