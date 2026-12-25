<?php

use App\Enums\Roles;
use App\Exports\BranchServicesExport;
use App\Models\Agent;
use App\Models\AgentService;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\ServiceTemplate;
use App\Models\User;
use App\Models\UserService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

uses(RefreshDatabase::class);

/**
 * Exporting/importing branch services in two sheets.
 *
 * Every sheet here is built from the export's own headings, not from retyped text: Arabic headings
 * are slugged to latin when read, and that is exactly what made earlier imports report success
 * having written zero rows.
 *
 * @param  array<int, array{title: string, headings: array<int, string>, rows: array<int, array<int, mixed>>}>  $sheets
 */
function branchServicesWorkbook(array $sheets): UploadedFile
{
    $spreadsheet = new Spreadsheet;
    $spreadsheet->removeSheetByIndex(0);

    foreach ($sheets as $index => $sheet) {
        $worksheet = $spreadsheet->createSheet($index);
        $worksheet->setTitle($sheet['title']);
        // strictNullComparison: without it a cell whose value is 0 counts as empty and is dropped,
        // and the active column is all zeros and ones.
        $worksheet->fromArray([$sheet['headings'], ...$sheet['rows']], null, 'A1', true);
    }

    $path = tempnam(sys_get_temp_dir(), 'branch-services').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return new UploadedFile($path, 'branch-services.xlsx', null, null, true);
}

/**
 * @param  array<int, array<int, mixed>>  $services
 * @param  array<int, array<int, mixed>>|null  $commissions
 */
function branchServicesSheet(array $services, ?array $commissions = null, ?array $agentCommissions = null): UploadedFile
{
    $sheets = [[
        'title' => BranchServicesExport::SERVICES_SHEET,
        'headings' => BranchServicesExport::serviceHeadings(),
        'rows' => $services,
    ]];

    // Sheets are matched by index, so the agents sheet needs the employees sheet before it, even if
    // empty.
    if ($commissions !== null || $agentCommissions !== null) {
        $sheets[] = [
            'title' => BranchServicesExport::COMMISSIONS_SHEET,
            'headings' => BranchServicesExport::commissionHeadings(),
            'rows' => $commissions ?? [],
        ];
    }

    if ($agentCommissions !== null) {
        $sheets[] = [
            'title' => BranchServicesExport::AGENT_COMMISSIONS_SHEET,
            'headings' => BranchServicesExport::agentCommissionHeadings(),
            'rows' => $agentCommissions,
        ];
    }

    return branchServicesWorkbook($sheets);
}

/**
 * A service row with all its columns at reasonable defaults, of which the test modifies what
 * concerns it.
 *
 * The union `+` rather than the spread `...`: spreading renumbers integer keys, so it appends the
 * overrides to the end of the row instead of replacing their columns. ksort comes after it because
 * the union keeps keys and does not order them — so an override of the second column used to come
 * out first and become the service's name.
 *
 * @param  array<int, mixed>  $overrides
 * @return array<int, mixed>
 */
function serviceRow(string $name, array $overrides = []): array
{
    $row = $overrides + [
        0 => $name,
        1 => '10.00',   // Commission rate
        2 => '5.00',    // Maximum discount
        3 => '',        // Highest price
        4 => '',        // Lowest price
        5 => 'بالوحدة', // Pricing type
        6 => '0.00',    // Meter price
        7 => '0.00',    // Agent commission per meter
        8 => 0,         // Has materials
        9 => '0.00',    // Materials cost
        10 => '',       // Note examples
        11 => 1,        // Active
    ];

    ksort($row);

    return array_values($row);
}

/**
 * A service attached to a branch. The attachment goes through the relation rather than
 * `BranchService::create()`: the model is a Pivot, so direct creation does not return a key to
 * build a commission row on.
 *
 * @param  array<string, mixed>  $pivot
 */
function attachedService(Branch $branch, string $name, array $pivot = []): BranchService
{
    $template = ServiceTemplate::factory()->create(['name' => $name]);
    $template->branches()->attach($branch->id, $pivot);

    return BranchService::query()
        ->where('branch_id', $branch->id)
        ->where('service_template_id', $template->id)
        ->firstOrFail();
}

beforeEach(function () {
    $this->withoutVite();
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->admin = User::factory()->create();
    $this->admin->addRole(Roles::BRANCH_ADMIN->value);
    $this->branch = Branch::factory()->create(['owner_id' => $this->admin->id]);
    $this->admin->update(['branch_id' => $this->branch->id]);

    $this->employee = User::factory()->create([
        'name' => 'أحمد علي',
        'username' => 'ahmed',
        'branch_id' => $this->branch->id,
    ]);
    $this->employee->addRole(Roles::EMPLOYEE->value);

    $this->agent = Agent::factory()->create([
        'name' => 'مكتب النور',
        'username' => 'alnoor',
        'branch_id' => $this->branch->id,
    ]);
    setAgentBranchTerms($this->agent, $this->branch->id, ['discount_mode' => 'rebate', 'rate' => 0]);

    $this->actingAs($this->admin);
});

describe('export', function () {
    it('writes the branch services sheet and the employee commissions sheet', function () {
        $service = attachedService($this->branch, 'طباعة ملونة', [
            'base_commission_pct' => 12.5,
            'max_discount_pct' => 20,
            'max_selling_price' => 90,
            'note_examples' => ['وجه واحد', 'وجهين'],
            'is_active' => true,
        ]);

        UserService::create([
            'user_id' => $this->employee->id,
            'branch_service_id' => $service->id,
            'commission_override_pct' => 7.25,
        ]);

        $sheets = (new BranchServicesExport($this->branch->id))->sheets();

        expect($sheets[0]->collection()->first())->toBe([
            'طباعة ملونة', '12.50', '20.00', '90.00', '', 'بالوحدة', '0.00', '0.00', 0, '0.00', 'وجه واحد | وجهين', 1,
        ]);

        expect($sheets[1]->collection()->first())->toBe(['طباعة ملونة', 'أحمد علي', 'ahmed', '7.25', $this->branch->name]);
    });

    it('narrows the services sheet to the screen filter and keeps every commission', function () {
        $wanted = attachedService($this->branch, 'تغليف حراري');
        $other = attachedService($this->branch, 'طباعة ملونة');
        attachedService($this->branch, 'تغليف سلك', ['is_active' => false]);

        foreach ([$wanted, $other] as $service) {
            UserService::create([
                'user_id' => $this->employee->id,
                'branch_service_id' => $service->id,
                'commission_override_pct' => 5,
            ]);
        }

        $sheets = (new BranchServicesExport($this->branch->id, ['search' => 'تغليف', 'status' => '1']))->sheets();

        expect($sheets[0]->collection()->pluck(0)->all())->toBe(['تغليف حراري'])
            ->and($sheets[1]->collection()->pluck(0)->all())->toEqualCanonicalizing(['تغليف حراري', 'طباعة ملونة']);
    });

    it('passes the screen filter from the export route to the sheet', function () {
        attachedService($this->branch, 'تغليف حراري');
        attachedService($this->branch, 'طباعة ملونة');

        Excel::fake();

        $this->get(route('branch-services.export', ['search' => 'تغليف']))->assertOk();

        Excel::assertDownloaded('branch-services-'.now()->format('Y-m-d').'.xlsx', function (BranchServicesExport $export) {
            expect($export->sheets()[0]->collection()->pluck(0)->all())->toBe(['تغليف حراري']);

            return true;
        });
    });

    it('leaves another branch out of the sheet', function () {
        attachedService(Branch::factory()->create(), 'خدمة فرعٍ آخر');

        expect((new BranchServicesExport($this->branch->id))->sheets()[0]->collection())->toBeEmpty();
    });

    it('answers the export route with a downloadable sheet', function () {
        $this->get(route('branch-services.export'))
            ->assertOk()
            ->assertDownload();
    });

    it('keeps an employee away from the export', function () {
        $this->actingAs($this->employee)
            ->get(route('branch-services.export'))
            ->assertForbidden();
    });
});

describe('import', function () {
    // Task 236: a file from another branch creates the importing branch its own copies, and does
    // not attach it to the general ones.
    it('creates its own copy of a general service the sheet names', function () {
        $general = ServiceTemplate::factory()->create(['name' => 'تغليف حراري']);

        $response = $this->post(route('branch-services.import'), [
            'file' => branchServicesSheet([serviceRow('تغليف حراري', [1 => '8.00', 2 => '3.00'])]),
        ])->assertOk();

        expect($response->json('totalRows'))->toBe(1);
        $copy = ServiceTemplate::query()->where('name', 'تغليف حراري')->where('branch_id', $this->branch->id)->firstOrFail();
        $this->assertDatabaseHas('branch_services', [
            'branch_id' => $this->branch->id,
            'service_template_id' => $copy->id,
            'base_commission_pct' => 8.00,
            'max_discount_pct' => 3.00,
        ]);
        $this->assertDatabaseMissing('branch_services', ['service_template_id' => $general->id]);
    });

    it('updates a general service already linked to the branch instead of copying it', function () {
        $service = attachedService($this->branch, 'تغليف حراري', ['base_commission_pct' => 5, 'max_discount_pct' => 0]);

        $this->post(route('branch-services.import'), [
            'file' => branchServicesSheet([serviceRow('تغليف حراري', [1 => '8.00', 2 => '3.00'])]),
        ])->assertOk();

        expect(ServiceTemplate::where('name', 'تغليف حراري')->count())->toBe(1)
            ->and((float) $service->fresh()->base_commission_pct)->toBe(8.0);
    });

    it('creates a branch-owned template for a name nobody defined yet', function () {
        $this->post(route('branch-services.import'), [
            'file' => branchServicesSheet([serviceRow('ليزر على الخشب')]),
        ])->assertOk();

        $this->assertDatabaseHas('service_templates', [
            'name' => 'ليزر على الخشب',
            'branch_id' => $this->branch->id,
        ]);
        expect(BranchService::where('branch_id', $this->branch->id)->count())->toBe(1);
    });

    it('never reaches a template another branch owns', function () {
        $other = Branch::factory()->create();
        ServiceTemplate::factory()->create(['name' => 'خدمة الجيران', 'branch_id' => $other->id]);

        $this->post(route('branch-services.import'), [
            'file' => branchServicesSheet([serviceRow('خدمة الجيران')]),
        ])->assertOk();

        // A new template owned by our branch, while the neighbouring template was neither touched
        // nor attached.
        expect(ServiceTemplate::where('name', 'خدمة الجيران')->count())->toBe(2);
        $this->assertDatabaseHas('service_templates', [
            'name' => 'خدمة الجيران',
            'branch_id' => $this->branch->id,
        ]);
    });

    it('updates the service of the same name instead of duplicating it', function () {
        $service = attachedService($this->branch, 'تجليد', [
            'base_commission_pct' => 5,
            'max_discount_pct' => 5,
        ]);

        $this->post(route('branch-services.import'), [
            'file' => branchServicesSheet([serviceRow('تجليد', [1 => '15.00'])]),
        ])->assertOk();

        expect(BranchService::where('branch_id', $this->branch->id)->count())->toBe(1);
        expect((float) $service->fresh()->base_commission_pct)->toBe(15.0);
    });

    it('leaves a column the sheet omits untouched', function () {
        $service = attachedService($this->branch, 'تجليد', [
            'base_commission_pct' => 5,
            'max_discount_pct' => 9,
            'max_selling_price' => 120,
        ]);

        // A sheet trimmed to two columns: the name and the commission.
        $this->post(route('branch-services.import'), [
            'file' => branchServicesWorkbook([[
                'title' => BranchServicesExport::SERVICES_SHEET,
                'headings' => ['الخدمة', 'نسبة العمولة'],
                'rows' => [['تجليد', '30.00']],
            ]]),
        ])->assertOk();

        $service->refresh();
        expect((float) $service->base_commission_pct)->toBe(30.0)
            ->and((float) $service->max_discount_pct)->toBe(9.0)
            ->and((float) $service->max_selling_price)->toBe(120.0);
    });

    it('opens a price cap the sheet emptied on purpose', function () {
        $service = attachedService($this->branch, 'تجليد', ['max_selling_price' => 120]);

        $this->post(route('branch-services.import'), [
            'file' => branchServicesSheet([serviceRow('تجليد')]),
        ])->assertOk();

        expect($service->fresh()->max_selling_price)->toBeNull();
    });

    it('reads a square-metre service with its metre price', function () {
        $this->post(route('branch-services.import'), [
            'file' => branchServicesSheet([serviceRow('بنر', [5 => 'بالمتر المربع', 6 => '25.00'])]),
        ])->assertOk();

        $service = BranchService::where('branch_id', $this->branch->id)->firstOrFail();
        expect($service->pricing_type->value)->toBe('sqm')
            ->and((float) $service->price_per_sqm)->toBe(25.0);
    });

    // The screen accepts a zero meter price, so a file exported by such a service comes back as it
    // left.
    it('accepts a measured service whose unit price is zero', function (string $pricing, string $type) {
        $response = $this->post(route('branch-services.import'), [
            'file' => branchServicesSheet([serviceRow('بنر', [5 => $pricing, 6 => '0.00'])]),
        ])->assertOk();

        $service = BranchService::where('branch_id', $this->branch->id)->sole();
        expect($response->json('skipped'))->toBeEmpty()
            ->and($service->pricing_type->value)->toBe($type)
            ->and((float) $service->price_per_sqm)->toBe(0.0);
    })->with([
        'square metre' => ['بالمتر المربع', 'sqm'],
        'linear metre' => ['بالمتر الطولي', 'linear'],
    ]);

    // Task 80: the third measuring unit comes in with the same sheet and column — the meter price
    // is read as the measuring unit's price whichever it is, so no new column and no new sheet.
    it('reads a linear-metre service with its metre price', function () {
        $this->post(route('branch-services.import'), [
            'file' => branchServicesSheet([serviceRow('شريط', [5 => 'بالمتر الطولي', 6 => '5.00'])]),
        ])->assertOk();

        $service = BranchService::where('branch_id', $this->branch->id)->firstOrFail();
        expect($service->pricing_type->value)->toBe('linear')
            ->and((float) $service->price_per_sqm)->toBe(5.0);
    });

    it('reports a row whose commission is out of range instead of writing it', function () {
        $response = $this->post(route('branch-services.import'), [
            'file' => branchServicesSheet([serviceRow('تجليد', [1 => '140.00'])]),
        ])->assertOk();

        expect($response->json('skipped'))->toHaveCount(1)
            ->and($response->json('skipped.0.reason'))->toContain('بين 0 و100');
        expect(ServiceTemplate::where('name', 'تجليد')->count())->toBe(0);
    });

    it('refuses a floor above the cap', function () {
        $response = $this->post(route('branch-services.import'), [
            'file' => branchServicesSheet([serviceRow('تجليد', [3 => '50.00', 4 => '80.00'])]),
        ])->assertOk();

        expect($response->json('skipped.0.reason'))->toContain('أقل سعر للبيع');
    });

    it('splits the note examples cell on its separator', function () {
        $this->post(route('branch-services.import'), [
            'file' => branchServicesSheet([serviceRow('تجليد', [10 => 'وجه واحد | وجهين | وجه واحد'])]),
        ])->assertOk();

        expect(BranchService::where('branch_id', $this->branch->id)->firstOrFail()->note_examples)
            ->toBe(['وجه واحد', 'وجهين']);
    });

    it('imports a file exported before task 227, ignoring its «تحضير» column', function () {
        $headings = BranchServicesExport::serviceHeadings();
        array_splice($headings, 8, 0, ['تحضير']);
        $row = serviceRow('تجليد', [8 => 1, 11 => 0]); // Has materials = 1, active = 0
        array_splice($row, 8, 0, [1]);                  // Tahazir = 1

        $this->post(route('branch-services.import'), [
            'file' => branchServicesWorkbook([[
                'title' => BranchServicesExport::SERVICES_SHEET,
                'headings' => $headings,
                'rows' => [$row],
            ]]),
        ])->assertOk();

        $service = BranchService::where('branch_id', $this->branch->id)->firstOrFail();
        expect($service->has_materials)->toBeTrue()
            ->and($service->is_active)->toBeFalse()
            ->and($service->is_tahazir)->toBeFalse();
    });
});

describe('employee commissions sheet', function () {
    it('sets a rate for the employee the second sheet names', function () {
        $this->post(route('branch-services.import'), [
            'file' => branchServicesSheet(
                [serviceRow('تجليد')],
                [['تجليد', 'أحمد علي', 'ahmed', '9.50']],
            ),
        ])->assertOk();

        $service = BranchService::where('branch_id', $this->branch->id)->firstOrFail();
        $this->assertDatabaseHas('user_services', [
            'user_id' => $this->employee->id,
            'branch_service_id' => $service->id,
            'commission_override_pct' => 9.50,
        ]);
    });

    it('clears a rate the sheet emptied — the zero fallback', function () {
        $service = attachedService($this->branch, 'تجليد');
        UserService::create([
            'user_id' => $this->employee->id,
            'branch_service_id' => $service->id,
            'commission_override_pct' => 4,
        ]);

        $this->post(route('branch-services.import'), [
            'file' => branchServicesSheet(
                [serviceRow('تجليد')],
                [['تجليد', 'أحمد علي', 'ahmed', '']],
            ),
        ])->assertOk();

        $this->assertDatabaseMissing('user_services', [
            'user_id' => $this->employee->id,
            'branch_service_id' => $service->id,
        ]);
    });

    it('reports an employee who is not in this branch', function () {
        $stranger = User::factory()->create(['name' => 'غريب', 'username' => 'stranger']);
        $stranger->addRole(Roles::EMPLOYEE->value);

        $response = $this->post(route('branch-services.import'), [
            'file' => branchServicesSheet(
                [serviceRow('تجليد')],
                [['تجليد', 'غريب', 'stranger', '9.00']],
            ),
        ])->assertOk();

        expect($response->json('skipped.0.reason'))->toContain('موظف غير معروف');
        expect(UserService::count())->toBe(0);
    });

    it('imports the services of another branch file but none of its commissions', function () {
        $response = $this->post(route('branch-services.import'), [
            'file' => branchServicesSheet(
                [serviceRow('تجليد', [1 => '8.00'])],
                [['تجليد', 'أحمد علي', 'ahmed', '9.00', 'فرع الرياض']],
                [['تجليد', 'مكتب النور', 'alnoor', 'نسبة مئوية', '5.00', 'فرع الرياض']],
            ),
        ])->assertOk();

        $this->assertDatabaseHas('branch_services', ['branch_id' => $this->branch->id, 'base_commission_pct' => 8.00]);
        expect(UserService::count())->toBe(0)
            ->and(AgentService::count())->toBe(0)
            ->and($response->json('skipped.0.reason'))->toContain('فرع آخر (فرع الرياض)')
            ->and($response->json('skipped.1.reason'))->toContain('فرع آخر (فرع الرياض)');
    });

    it('reads the commissions of a file this branch exported', function () {
        $this->post(route('branch-services.import'), [
            'file' => branchServicesSheet(
                [serviceRow('تجليد')],
                [['تجليد', 'أحمد علي', 'ahmed', '9.00', $this->branch->name]],
            ),
        ])->assertOk();

        expect((float) UserService::sole()->commission_override_pct)->toBe(9.0);
    });

    it('reports a service the branch does not carry', function () {
        $response = $this->post(route('branch-services.import'), [
            'file' => branchServicesSheet(
                [],
                [['خدمة لا وجود لها', 'أحمد علي', 'ahmed', '9.00']],
            ),
        ])->assertOk();

        expect($response->json('skipped.0.reason'))->toContain('غير مرتبطة بهذا الفرع');
    });
});

describe('preview', function () {
    it('describes the file without writing a single row', function () {
        $response = $this->post(route('branch-services.import.preview'), [
            'file' => branchServicesSheet([serviceRow('تجليد')]),
        ])->assertOk();

        expect($response->json('dryRun'))->toBeTrue()
            ->and($response->json('totalRows'))->toBe(1)
            ->and($response->json('token'))->not->toBeNull();

        expect(BranchService::count())->toBe(0);
        expect(ServiceTemplate::where('name', 'تجليد')->count())->toBe(0);
    });

    it('commits the very file the preview parked', function () {
        $token = $this->post(route('branch-services.import.preview'), [
            'file' => branchServicesSheet([serviceRow('تجليد')]),
        ])->json('token');

        $this->post(route('branch-services.import'), ['token' => $token])->assertOk();

        expect(BranchService::where('branch_id', $this->branch->id)->count())->toBe(1);
    });

    it('keeps an employee away from the import', function () {
        $this->actingAs($this->employee)
            ->post(route('branch-services.import.preview'), [
                'file' => branchServicesSheet([serviceRow('تجليد')]),
            ])
            ->assertForbidden();
    });

    // Task 153: the third sheet — agent commissions.
    it('exports the agent commissions sheet', function () {
        $service = attachedService($this->branch, 'طباعة ملونة');
        AgentService::create([
            'agent_id' => $this->agent->id,
            'branch_service_id' => $service->id,
            'commission_type' => 'fixed',
            'commission_value' => 3,
        ]);

        $sheets = (new BranchServicesExport($this->branch->id))->sheets();

        expect($sheets[2]->collection()->first())->toBe(['طباعة ملونة', 'مكتب النور', 'alnoor', 'مبلغ ثابت', '3.00', $this->branch->name]);
    });

    it('sets an agent commission the third sheet names', function () {
        $this->post(route('branch-services.import'), [
            'file' => branchServicesSheet([serviceRow('تجليد')], null, [['تجليد', 'مكتب النور', 'alnoor', 'نسبة مئوية', '6.50']]),
        ])->assertOk();

        $rate = AgentService::sole();
        expect($rate->agent_id)->toBe($this->agent->id)
            ->and($rate->commission_type->value)->toBe('percentage')
            ->and((float) $rate->commission_value)->toBe(6.5);
    });

    it('clears an agent commission whose type the sheet emptied', function () {
        $service = attachedService($this->branch, 'تجليد');
        AgentService::create([
            'agent_id' => $this->agent->id,
            'branch_service_id' => $service->id,
            'commission_type' => 'fixed',
            'commission_value' => 3,
        ]);

        $this->post(route('branch-services.import'), [
            'file' => branchServicesSheet([serviceRow('تجليد')], null, [['تجليد', 'مكتب النور', 'alnoor', '', '']]),
        ])->assertOk();

        expect(AgentService::count())->toBe(0);
    });

    it('skips an agent not linked to this branch and a per-unit rate on a unit service', function () {
        Agent::factory()->create(['name' => 'غريب', 'username' => 'stranger']);

        $this->post(route('branch-services.import'), [
            'file' => branchServicesSheet([serviceRow('تجليد')], null, [
                ['تجليد', 'غريب', 'stranger', 'مبلغ ثابت', '2'],
                ['تجليد', 'مكتب النور', 'alnoor', 'لكل وحدة قياس', '2'],
            ]),
        ])->assertOk();

        expect(AgentService::count())->toBe(0);
    });

    it('serves the import template', function () {
        $this->get(route('branch-services.import.template'))
            ->assertOk()
            ->assertDownload('branch-services-template.xlsx');
    });
});
