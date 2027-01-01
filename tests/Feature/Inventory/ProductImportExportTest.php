<?php

use App\Actions\StockMovement\RecordStockMovementAction;
use App\Enums\Roles;
use App\Enums\StockMovementTypeEnum;
use App\Exports\ProductCategoriesExport;
use App\Exports\ProductsExport;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductUnit;
use App\Models\StockMovement;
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
 * Task 72: import/export of products and their categories.
 *
 * The regression these tests pin is the same one that bit the service catalogue: Arabic headings
 * are slugged to latin when read, so a sheet exported a moment ago used to import zero rows and
 * report success. That is why every sheet here is built from the export's own headings.
 */
function importedSheet(array $headings, array $rows, string $name): UploadedFile
{
    $spreadsheet = new Spreadsheet;
    // strictNullComparison: without it fromArray compares every cell to null loosely, so a cell
    // whose value is 0 (the "active" column) counts as empty and is dropped from the sheet.
    $spreadsheet->getActiveSheet()->fromArray([$headings, ...$rows], null, 'A1', true);

    $path = tempnam(sys_get_temp_dir(), 'import').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    // A real xlsx sheet, not CSV: detecting the type of a one-line Arabic CSV file is erratic, so
    // it fails the `mimes` rule before the import is even reached.
    return new UploadedFile($path, $name, null, null, true);
}

/** @param array<int, array<int, mixed>> $rows */
function exportedProductsSheet(array $rows): UploadedFile
{
    return importedSheet((new ProductsExport)->headings(), $rows, 'products.xlsx');
}

/** @param array<int, array<int, mixed>> $rows */
function exportedCategoriesSheet(array $rows): UploadedFile
{
    return importedSheet((new ProductCategoriesExport)->headings(), $rows, 'product-categories.xlsx');
}

beforeEach(function () {
    $this->withoutVite();
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->admin = User::factory()->create();
    $this->admin->addRole(Roles::BRANCH_ADMIN->value);
    $this->branch = Branch::factory()->create(['owner_id' => $this->admin->id]);
    $this->admin->update(['branch_id' => $this->branch->id]);

    $this->category = ProductCategory::factory()->create(['name' => 'قرطاسية']);
    $this->unit = ProductUnit::factory()->create(['name' => 'قطعة']);

    $this->actingAs($this->admin);
});

describe('product categories', function () {
    it('exports every category as a sheet', function () {
        ProductCategory::factory()->create(['name' => 'أحبار', 'is_active' => false]);

        $rows = (new ProductCategoriesExport)->collection();

        expect($rows->pluck(0)->all())->toEqualCanonicalizing(['قرطاسية', 'أحبار']);
    });

    it('exports only the categories the screen filters to', function () {
        ProductCategory::factory()->create(['name' => 'أحبار', 'is_active' => false]);
        ProductCategory::factory()->create(['name' => 'أحبار ملونة', 'is_active' => true]);

        Excel::fake();

        $this->get(route('product-categories.export', ['search' => 'أحبار', 'status' => '1']))->assertOk();

        Excel::assertDownloaded('product-categories-'.now()->format('Y-m-d').'.xlsx', function (ProductCategoriesExport $export) {
            expect($export->collection()->pluck(0)->all())->toBe(['أحبار ملونة']);

            return true;
        });
    });

    it('imports a sheet carrying the very headings the export writes', function () {
        $response = $this->post(route('product-categories.import'), [
            'file' => exportedCategoriesSheet([['ورق', 1], ['أحبار', 0]]),
        ])->assertOk();

        expect($response->json('totalRows'))->toBe(2);
        $this->assertDatabaseHas('product_categories', ['name' => 'ورق', 'is_active' => true]);
        $this->assertDatabaseHas('product_categories', ['name' => 'أحبار', 'is_active' => false]);
    });

    it('updates a category of the same name instead of duplicating it', function () {
        // Task 237: the branch manager updates their branch's categories alone.
        $this->category->branches()->sync([$this->branch->id]);

        $this->post(route('product-categories.import'), [
            'file' => exportedCategoriesSheet([['قرطاسية', 0]]),
        ])->assertOk();

        expect(ProductCategory::where('name', 'قرطاسية')->count())->toBe(1)
            ->and($this->category->refresh()->is_active)->toBeFalse();
    });

    // Task 237: a new one goes to the importer's branch, and the branch manager does not edit a
    // general one.
    it('creates new categories for the importing branch and skips general ones', function () {
        $response = $this->post(route('product-categories.import'), [
            'file' => exportedCategoriesSheet([['قرطاسية', 0], ['ورق', 1]]),
        ])->assertOk();

        expect($this->category->refresh()->is_active)->toBeTrue()
            ->and(ProductCategory::firstWhere('name', 'ورق')->branchIds())->toBe([$this->branch->id])
            ->and($response->json('skipped.0.reason'))->toContain('مدير النظام');
    });

    it('previews without writing a row', function () {
        $response = $this->post(route('product-categories.import.preview'), [
            'file' => exportedCategoriesSheet([['ورق', 1]]),
        ])->assertOk();

        expect($response->json('dryRun'))->toBeTrue();
        $this->assertDatabaseMissing('product_categories', ['name' => 'ورق']);
    });
});

describe('products', function () {
    it('exports the rows of one branch alone', function () {
        $other = Branch::factory()->create();

        Product::factory()->create([
            'branch_id' => $this->branch->id,
            'category_id' => $this->category->id,
            'unit_id' => $this->unit->id,
            'sku' => 'SKU-MINE',
        ]);
        Product::factory()->create([
            'branch_id' => $other->id,
            'category_id' => $this->category->id,
            'unit_id' => $this->unit->id,
            'sku' => 'SKU-THEIRS',
        ]);

        $rows = (new ProductsExport($this->branch->id))->collection();

        expect($rows->pluck(0)->all())->toBe(['SKU-MINE']);
    });

    it('exports only the products the screen filters to', function () {
        $other = ProductCategory::factory()->create();

        foreach ([['SKU-A', $this->category->id], ['SKU-B', $other->id], ['XYZ', $this->category->id]] as [$sku, $categoryId]) {
            Product::factory()->create([
                'branch_id' => $this->branch->id,
                'category_id' => $categoryId,
                'unit_id' => $this->unit->id,
                'sku' => $sku,
            ]);
        }

        Excel::fake();

        $this->get(route('inventory.products.export', ['search' => 'SKU', 'category_id' => $this->category->id]))->assertOk();

        $file = 'products-branch-'.$this->branch->id.'-'.now()->format('Y-m-d').'.xlsx';
        Excel::assertDownloaded($file, function (ProductsExport $export) {
            expect($export->collection()->pluck(0)->all())->toBe(['SKU-A']);

            return true;
        });
    });

    it('creates a product from a row whose sku is new', function () {
        $response = $this->post(route('inventory.products.import'), [
            'file' => exportedProductsSheet([
                ['SKU-NEW', 'ورق A4', 'قرطاسية', 'قطعة', '12.00', '18.00', '5', '', 'بالقطعة', '', '', 1, '', ''],
            ]),
        ])->assertOk();

        expect($response->json('totalRows'))->toBe(1);
        $this->assertDatabaseHas('products', [
            'sku' => 'SKU-NEW',
            'branch_id' => $this->branch->id,
            'name' => 'ورق A4',
            'cost_price' => 12,
            'selling_price' => 18,
        ]);
    });

    it('updates the product of the same sku instead of duplicating it', function () {
        Product::factory()->create([
            'branch_id' => $this->branch->id,
            'category_id' => $this->category->id,
            'unit_id' => $this->unit->id,
            'sku' => 'SKU-A',
            'selling_price' => 10,
        ]);

        $this->post(route('inventory.products.import'), [
            'file' => exportedProductsSheet([
                ['SKU-A', 'ورق A4', 'قرطاسية', 'قطعة', '12.00', '25.00', '5', '', 'بالقطعة', '', '', 1, '', ''],
            ]),
        ])->assertOk();

        $products = Product::where('sku', 'SKU-A')->get();

        expect($products)->toHaveCount(1)
            ->and((float) $products->first()->selling_price)->toBe(25.0);
    });

    it('rejects the row whose category name is unknown, with its reason', function () {
        $response = $this->post(route('inventory.products.import'), [
            'file' => exportedProductsSheet([
                ['SKU-X', 'ورق', 'فئة لا وجود لها', 'قطعة', '12.00', '18.00', '5', '', 'بالقطعة', '', '', 1, '', ''],
            ]),
        ])->assertOk();

        expect($response->json('skipped'))->toHaveCount(1)
            ->and($response->json('skipped.0.reason'))->toContain('فئة غير معروفة');
        $this->assertDatabaseMissing('products', ['sku' => 'SKU-X']);
    });

    it('keeps the balance of a product that has movements, and says so', function () {
        $product = Product::factory()->create([
            'branch_id' => $this->branch->id,
            'category_id' => $this->category->id,
            'unit_id' => $this->unit->id,
            'sku' => 'SKU-S',
            'current_stock' => 0,
        ]);

        app(RecordStockMovementAction::class)
            ->handle($product, StockMovementTypeEnum::OPENING_STOCK, 7);

        $response = $this->post(route('inventory.products.import'), [
            'file' => exportedProductsSheet([
                // The last column, "current stock", carries 999 — and is refused out loud.
                ['SKU-S', 'ورق', 'قرطاسية', 'قطعة', '12.00', '18.00', '5', '', 'بالقطعة', '', '', 1, '', '999'],
            ]),
        ])->assertOk();

        $counts = collect($response->json('summary'))->pluck('value', 'key');

        expect($counts['stockIgnored'])->toBe(1)
            ->and($product->refresh()->current_stock)->toEqual(7)
            ->and($response->json('warnings.0.reason'))->toContain('999')
            ->and(StockMovement::where('product_id', $product->id)->count())->toBe(1);
    });

    describe('task 290 — opening stock from the sheet', function () {
        beforeEach(function () {
            $this->sheet = fn (string $stock, string $sku = 'SKU-O') => ['file' => exportedProductsSheet([
                [$sku, 'ورق', 'قرطاسية', 'قطعة', '12.00', '18.00', '5', '', 'بالقطعة', '', '', 1, '', $stock],
            ])];
        });

        it('opens the balance of a new product once, however often the file is imported', function () {
            $first = $this->post(route('inventory.products.import'), ($this->sheet)('17'))->assertOk();
            $second = $this->post(route('inventory.products.import'), ($this->sheet)('17'))->assertOk();

            $product = Product::firstWhere('sku', 'SKU-O');
            $movement = StockMovement::where('product_id', $product->id)->sole();

            expect((float) $product->current_stock)->toBe(17.0)
                ->and($movement->type)->toBe(StockMovementTypeEnum::OPENING_STOCK)
                ->and((float) $movement->unit_cost)->toBe(12.0)
                ->and($movement->created_by)->toBe($this->admin->id)
                ->and(collect($first->json('summary'))->pluck('value', 'key')['stockOpened'])->toBe(1)
                // The same quantity as the balance is not worth a warning.
                ->and($second->json('warnings'))->toBe([]);
        });

        it('fills an existing product that has no movements yet', function () {
            $product = Product::factory()->create([
                'branch_id' => $this->branch->id, 'category_id' => $this->category->id, 'unit_id' => $this->unit->id, 'sku' => 'SKU-O',
            ]);

            $this->post(route('inventory.products.import'), ($this->sheet)('5.1'))->assertOk();

            expect((float) $product->refresh()->current_stock)->toBe(5.1);
        });

        it('imports the product without its negative quantity, with a warning', function () {
            $response = $this->post(route('inventory.products.import'), ($this->sheet)('-90'))->assertOk();

            expect((float) Product::firstWhere('sku', 'SKU-O')->current_stock)->toBe(0.0)
                ->and(StockMovement::count())->toBe(0)
                ->and($response->json('skipped'))->toBe([])
                ->and($response->json('warnings.0.reason'))->toContain('-90');
        });

        it('previews the opening balance without writing it', function () {
            $response = $this->post(route('inventory.products.import.preview'), ($this->sheet)('17'))->assertOk();

            expect(collect($response->json('summary'))->pluck('value', 'key')['stockOpened'])->toBe(1)
                ->and(StockMovement::count())->toBe(0);
        });
    });

    describe('task 295 — a sheet row never lands on another product', function () {
        beforeEach(function () {
            $this->superAdmin = User::factory()->create();
            $this->superAdmin->addRole(Roles::SUPER_ADMIN->value);

            $this->product = fn (string $sku, string $name) => Product::factory()->create([
                'branch_id' => $this->branch->id, 'category_id' => $this->category->id, 'unit_id' => $this->unit->id,
                'sku' => $sku, 'name' => $name, 'selling_price' => 10,
            ]);
            $this->importRows = fn (array ...$rows) => $this->post(route('inventory.products.import'), [
                'branch' => $this->branch->id,
                'file' => exportedProductsSheet(array_map(
                    fn (array $row) => [$row[0], $row[1], 'قرطاسية', 'قطعة', '12.00', '18.00', '5', '', 'بالقطعة', '', '', 1, '', ''],
                    $rows,
                )),
            ])->assertOk();
        });

        it('skips a row whose sku and name belong to two different products', function (string $actor) {
            ($this->product)('33', 'أقلام سبورة');
            $other = ($this->product)('34', 'اسطنبة أزرق');

            $this->actingAs($this->{$actor});
            $response = ($this->importRows)(['34', 'أقلام سبورة']);

            expect($response->json('skipped.0.reason'))->toContain('اسطنبة أزرق')->toContain('33')
                ->and($other->refresh()->name)->toBe('اسطنبة أزرق')
                ->and((float) $other->selling_price)->toBe(10.0);
        })->with(['superAdmin', 'admin']);

        it('renames to a name no other product has, and says so', function () {
            $product = ($this->product)('34', 'اسطنبة أزرق');

            $this->actingAs($this->superAdmin);
            $response = ($this->importRows)(['34', 'اسطنبة أحمر']);

            expect($product->refresh()->name)->toBe('اسطنبة أحمر')
                ->and($response->json('warnings.0.reason'))->toContain('اسطنبة أزرق')->toContain('اسطنبة أحمر');
        });

        it('tells a branch admin that the file name was not taken', function () {
            $product = ($this->product)('34', 'اسطنبة أزرق');

            $response = ($this->importRows)(['34', 'اسطنبة أحمر']);

            expect($product->refresh()->name)->toBe('اسطنبة أزرق')
                ->and((float) $product->selling_price)->toBe(18.0)
                ->and($response->json('warnings.0.reason'))->toContain('لم يُؤخذ');
        });

        it('skips a product deleted from the branch and imports the rest of the file', function () {
            ($this->product)('33', 'أقلام سبورة')->delete();

            $response = ($this->importRows)(['33', 'أقلام سبورة'], ['50', 'ورق']);

            expect($response->json('skipped'))->toHaveCount(1)
                ->and($response->json('skipped.0.reason'))->toContain('محذوف')
                ->and(Product::where('sku', '50')->exists())->toBeTrue();
        });
    });

    describe('task 295 — a new sku for an existing name changes the card sku', function () {
        beforeEach(function () {
            $this->superAdmin = User::factory()->create();
            $this->superAdmin->addRole(Roles::SUPER_ADMIN->value);
            $this->other = Branch::factory()->create();

            $this->product = fn (string $sku, string $name, ?Branch $branch = null) => Product::factory()->create([
                'branch_id' => ($branch ?? $this->branch)->id, 'category_id' => $this->category->id, 'unit_id' => $this->unit->id,
                'sku' => $sku, 'name' => $name,
            ]);
            $this->sheet = fn (array ...$rows) => [
                'branch' => $this->branch->id,
                'file' => exportedProductsSheet(array_map(
                    fn (array $row) => [$row[0], $row[1], $row[2] ?? 'قرطاسية', 'قطعة', '12.00', '18.00', '5', '', 'بالقطعة', '', '', 1, '', $row[3] ?? ''],
                    $rows,
                )),
            ];
            $this->importRows = fn (array ...$rows) => $this->post(route('inventory.products.import'), ($this->sheet)(...$rows))->assertOk();
            $this->actingAs($this->superAdmin);
        });

        it('updates it in every branch and keeps the product and its stock', function () {
            $mine = ($this->product)('33', 'أقلام سبورة');
            $theirs = ($this->product)('33', 'أقلام سبورة', $this->other);
            app(RecordStockMovementAction::class)->handle($mine, StockMovementTypeEnum::OPENING_STOCK, 7);

            $response = ($this->importRows)(['pe-04', 'اقلام سبوره', 'قرطاسية', '99']);
            $counts = collect($response->json('summary'))->pluck('value', 'key');

            expect($mine->refresh()->sku)->toBe('PE-04')
                ->and($theirs->refresh()->sku)->toBe('PE-04')
                ->and((float) $mine->current_stock)->toBe(7.0)
                ->and((float) $mine->selling_price)->toBe(18.0)
                ->and(Product::count())->toBe(2)
                ->and($counts['skuChanged'])->toBe(1)
                ->and($counts['productsUpdated'])->toBe(1)
                // Both notes of the row: the SKU, and the quantity that was not taken.
                ->and($response->json('warnings.0.reason'))->toContain('33')->toContain('PE-04')->toContain('99');
        });

        it('links the card to a branch that did not have it, under the new sku', function () {
            ($this->product)('33', 'أقلام سبورة', $this->other);

            ($this->importRows)(['PE-04', 'أقلام سبورة']);

            expect(Product::pluck('sku')->all())->toBe(['PE-04', 'PE-04'])
                ->and(Product::distinct()->count('product_master_id'))->toBe(1);
        });

        it('previews the change without writing it', function () {
            $product = ($this->product)('33', 'أقلام سبورة');

            $response = $this->post(route('inventory.products.import.preview'), ($this->sheet)(['PE-04', 'أقلام سبورة']))->assertOk();

            expect($response->json('warnings.0.reason'))->toContain('33')->toContain('PE-04')
                ->and($product->refresh()->sku)->toBe('33');
        });

        it('leaves the sku alone for a branch admin and for a row that fails another check', function () {
            $product = ($this->product)('33', 'أقلام سبورة');

            $unknown = ($this->importRows)(['PE-04', 'أقلام سبورة', 'فئة مجهولة']);
            $this->actingAs($this->admin);
            $refused = ($this->importRows)(['PE-04', 'أقلام سبورة']);

            expect($unknown->json('skipped.0.reason'))->toContain('فئة غير معروفة')
                ->and($refused->json('skipped.0.reason'))->toContain('لمدير النظام')
                ->and($product->refresh()->sku)->toBe('33');
        });

        it('does not link another branch card for a branch admin, by sku or by name (task 302)', function () {
            Product::factory()->create(['name' => 'أقلام سبورة', 'sku' => '33']);
            $this->actingAs($this->admin);

            $response = ($this->importRows)(['33', 'أقلام سبورة'], ['PE-04', 'أقلام سبورة']);

            expect($response->json('skipped.*.reason'))->toHaveCount(2)->each->toContain('غير مربوط بفرعك')
                ->and(Product::count())->toBe(1);
        });

        it('takes the first of two rows with the same name', function () {
            $response = ($this->importRows)(['A-1', 'أقلام سبورة'], ['A-2', 'أقلام سبورة']);

            expect(Product::sole()->sku)->toBe('A-1')
                ->and($response->json('skipped.0.reason'))->toContain('مكرر في الملف');
        });

        it('skips a product deleted from the branch without changing its sku', function () {
            $product = ($this->product)('33', 'أقلام سبورة');
            $product->delete();

            $response = ($this->importRows)(['PE-04', 'أقلام سبورة']);

            expect($response->json('skipped.0.reason'))->toContain('محذوف')
                ->and($product->refresh()->sku)->toBe('33');
        });
    });

    describe('selling in the POS and its commission from the sheet', function () {
        beforeEach(function () {
            $this->employee = User::factory()->create(['branch_id' => $this->branch->id, 'base_commission_pct' => 30]);
            $this->employee->addRole(Roles::EMPLOYEE->value);

            $this->row = fn (mixed $sell, mixed $pct) => ['SKU-POS', 'ورق', 'قرطاسية', 'قطعة', '12.00', '18.00', '5', '', 'بالقطعة', '', '', 1, '', '', $sell, $pct];
            $this->importRow = fn (mixed $sell, mixed $pct) => $this->post(route('inventory.products.import'), [
                'file' => exportedProductsSheet([($this->row)($sell, $pct)]),
            ])->assertOk();
            $this->rate = fn () => (float) UserService::where('user_id', $this->employee->id)->value('commission_override_pct');
            $this->onSale = fn () => Product::firstWhere('sku', 'SKU-POS')->isSoldInPos();
        });

        it('enables a new product with the typed rate, or the base one when empty', function (mixed $pct, float $expected) {
            ($this->importRow)(1, $pct);

            expect(($this->onSale)())->toBeTrue()->and(($this->rate)())->toBe($expected);
        })->with([['10', 10.0], ['', 30.0]]);

        it('leaves a new product off sale when the cell is empty', function () {
            ($this->importRow)('', '10');

            expect(BranchService::count())->toBe(0);
        });

        it('takes the materials deduction from its column, and leaves it alone on an empty cell', function () {
            $import = fn (mixed $deduct, mixed $sell = 1) => $this->post(route('inventory.products.import'), [
                'file' => exportedProductsSheet([[...($this->row)($sell, '10'), $deduct]]),
            ])->assertOk();
            $deducts = fn () => BranchService::sole()->deduct_materials;

            expect($import(0, '')->json('warnings.0.reason'))->toContain('غير مفعّل في نقطة البيع')
                ->and(BranchService::count())->toBe(0);

            $import('');
            expect($deducts())->toBeTrue();

            expect($import(0)->json('warnings.0.reason'))->toContain('لا تُخصم الخامات')
                ->and($deducts())->toBeFalse()
                ->and(array_combine((new ProductsExport)->headings(), (new ProductsExport)->collection()->sole())['خصم الخامات من العمولة'])->toBe(0);

            $import('');
            expect($deducts())->toBeFalse();

            $import(1);
            expect($deducts())->toBeTrue();
        });

        it('stops on an empty cell and comes back with the base commission', function () {
            ($this->importRow)(1, '10');
            $response = ($this->importRow)('', '10');

            expect(($this->onSale)())->toBeFalse()
                ->and($response->json('warnings.0.reason'))->toContain('يتوقف بيعه');

            ($this->importRow)(1, '');

            expect(($this->onSale)())->toBeTrue()
                ->and(($this->rate)())->toBe(30.0)
                ->and(BranchService::count())->toBe(1);
        });

        it('replaces custom rates only when the rate in the file changed', function () {
            ($this->importRow)(1, '10');
            UserService::query()->update(['commission_override_pct' => 22, 'commission_amount' => 3]);

            ($this->importRow)(1, '10');
            expect(($this->rate)())->toBe(22.0);

            ($this->importRow)(1, '15');
            expect(($this->rate)())->toBe(15.0)
                ->and(UserService::sole()->commission_amount)->toBeNull();

            ($this->importRow)(1, '');
            expect(($this->rate)())->toBe(30.0);

            ($this->importRow)(1, '0');
            expect(($this->rate)())->toBe(0.0);
        });

        it('changes nothing when its own export is imported back, or an older file without the columns', function () {
            ($this->importRow)(1, '10');
            UserService::query()->update(['commission_override_pct' => 22]);
            $row = (new ProductsExport($this->branch->id))->collection()->first();
            expect(array_slice($row, -3))->toBe([1, 10.0, 1]);

            foreach ([exportedProductsSheet([$row]), importedSheet(array_slice((new ProductsExport)->headings(), 0, 14), [array_slice($row, 0, 14)], 'old.xlsx')] as $file) {
                $response = $this->post(route('inventory.products.import'), ['file' => $file])->assertOk();

                expect($response->json('warnings'))->toBe([])
                    ->and(($this->onSale)())->toBeTrue()
                    ->and(($this->rate)())->toBe(22.0);
            }
        });

        it('refuses a rate that is not between 0 and 100, and previews without writing', function () {
            expect(($this->importRow)(1, '120')->json('skipped.0.reason'))->toContain('عمولة الموظفين');

            $this->post(route('inventory.products.import.preview'), ['file' => exportedProductsSheet([($this->row)(1, '10')])])->assertOk();

            expect(Product::count())->toBe(0)->and(BranchService::count())->toBe(0);
        });
    });

    it('names the quantity of a skipped row, unless it is empty or zero', function () {
        Product::factory()->create(['name' => 'أقلام سبورة', 'sku' => '33']);
        $row = fn (string $stock) => ['33', 'أقلام سبورة', 'قرطاسية', 'قطعة', '12.00', '18.00', '5', '', 'بالقطعة', '', '', 1, '', $stock];

        $response = $this->post(route('inventory.products.import'), [
            'file' => exportedProductsSheet([$row('99'), $row('0.00'), $row('')]),
        ])->assertOk();

        expect($response->json('skipped.0.reason'))->toContain('غير مربوط بفرعك')->toContain('كمية الملف 99 لم تُستورد')
            ->and($response->json('skipped.1.reason'))->not->toContain('كمية الملف')
            ->and($response->json('skipped.2.reason'))->not->toContain('كمية الملف')
            ->and(collect($response->json('summary'))->pluck('value', 'key')['stockIgnored'])->toBe(0);
    });

    it('pins the import to the branch admin own branch', function () {
        $other = Branch::factory()->create();

        $this->post(route('inventory.products.import'), [
            'branch' => $other->id, // Ignored: the destination comes from the server, not from the request
            'file' => exportedProductsSheet([
                ['SKU-P', 'ورق', 'قرطاسية', 'قطعة', '12.00', '18.00', '5', '', 'بالقطعة', '', '', 1, '', ''],
            ]),
        ])->assertOk();

        $this->assertDatabaseHas('products', ['sku' => 'SKU-P', 'branch_id' => $this->branch->id]);
    });

    it('refuses a super admin import that names no branch', function () {
        $superAdmin = User::factory()->create();
        $superAdmin->addRole(Roles::SUPER_ADMIN->value);

        $this->actingAs($superAdmin)
            ->post(route('inventory.products.import'), [
                'file' => exportedProductsSheet([
                    ['SKU-Q', 'ورق', 'قرطاسية', 'قطعة', '12.00', '18.00', '5', '', 'بالقطعة', '', '', 1, '', ''],
                ]),
            ])
            ->assertSessionHasErrors('branch');

        $this->assertDatabaseMissing('products', ['sku' => 'SKU-Q']);
    });

    it('keeps the accountant out of the import', function () {
        $accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $accountant->addRole(Roles::ACCOUNTANT->value);

        $this->actingAs($accountant)
            ->post(route('inventory.products.import'), [
                'file' => exportedProductsSheet([
                    ['SKU-R', 'ورق', 'قرطاسية', 'قطعة', '12.00', '18.00', '5', '', 'بالقطعة', '', '', 1, '', ''],
                ]),
            ])
            ->assertForbidden();
    });
});
