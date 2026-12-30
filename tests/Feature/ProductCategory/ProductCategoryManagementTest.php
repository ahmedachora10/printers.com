<?php

use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductMaster;
use App\Models\ProductUnit;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

describe('ProductCategory Management', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branchAdmin = User::factory()->create();
        $this->branchAdmin->addRole('branch-admin');
        $this->branch = Branch::factory()->create(['owner_id' => $this->branchAdmin->id]);
        $this->branchAdmin->update(['branch_id' => $this->branch->id]);
        $this->actingAs($this->branchAdmin);
    });

    // ── INDEX ──────────────────────────────────────────────────────

    it('allows branch-admin to view product category list', function () {
        ProductCategory::factory()->count(3)->create();

        $this->get(route('product-categories.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('product-categories/index'));
    });

    it('allows super-admin to view product category list', function () {
        $superAdmin = User::factory()->create();
        $superAdmin->addRole('super-admin');
        $this->actingAs($superAdmin);

        $this->get(route('product-categories.index'))->assertOk();
    });

    it('prevents employee from viewing product category list', function () {
        $employee = User::factory()->create(['branch_id' => Branch::factory()]);
        $employee->addRole('employee');
        $this->actingAs($employee);

        $this->get(route('product-categories.index'))->assertForbidden();
    });

    // ── STORE ──────────────────────────────────────────────────────

    it('creates a product category with valid data', function () {
        $this->post(route('product-categories.store'), [
            'name' => 'ورق طباعة',
            'is_active' => true,
        ])->assertRedirect(route('product-categories.index'));

        $this->assertDatabaseHas('product_categories', [
            'name' => 'ورق طباعة',
            'is_active' => true,
        ]);
        // Task 237: the branch manager's category belongs to their branch.
        expect(ProductCategory::firstWhere('name', 'ورق طباعة')->branchIds())->toBe([$this->branch->id]);
    });

    it('fails to create a product category without a name', function () {
        $this->post(route('product-categories.store'), [])
            ->assertSessionHasErrors(['name']);
    });

    it('fails to create a product category with a name exceeding 255 characters', function () {
        $this->post(route('product-categories.store'), ['name' => str_repeat('أ', 256)])
            ->assertSessionHasErrors(['name']);
    });

    // ── UPDATE ─────────────────────────────────────────────────────

    it('updates a product category name', function () {
        $category = ProductCategory::factory()->forBranches($this->branch->id)->create();

        $this->put(route('product-categories.update', $category), ['name' => 'أحبار وأصباغ'])
            ->assertRedirect(route('product-categories.index'));

        $this->assertDatabaseHas('product_categories', [
            'id' => $category->id,
            'name' => 'أحبار وأصباغ',
        ]);
    });

    // ── TOGGLE STATUS ──────────────────────────────────────────────

    it('toggles product category status from active to inactive', function () {
        $category = ProductCategory::factory()->forBranches($this->branch->id)->create(['is_active' => true]);

        $this->patch(route('product-categories.toggle-status', $category))
            ->assertRedirect(route('product-categories.index'));

        $this->assertDatabaseHas('product_categories', ['id' => $category->id, 'is_active' => false]);
    });

    it('toggles product category status from inactive to active', function () {
        $category = ProductCategory::factory()->forBranches($this->branch->id)->create(['is_active' => false]);

        $this->patch(route('product-categories.toggle-status', $category))
            ->assertRedirect(route('product-categories.index'));

        $this->assertDatabaseHas('product_categories', ['id' => $category->id, 'is_active' => true]);
    });

    // ── DELETE ─────────────────────────────────────────────────────

    it('deletes a product category not referenced by any product', function () {
        $category = ProductCategory::factory()->forBranches($this->branch->id)->create();

        $this->delete(route('product-categories.destroy', $category))
            ->assertRedirect(route('product-categories.index'));

        $this->assertDatabaseMissing('product_categories', ['id' => $category->id]);
    });

    describe('refusing to delete a category in use (task 287)', function () {
        beforeEach(function () {
            $this->superAdmin = User::factory()->create();
            $this->superAdmin->addRole('super-admin');
            $this->actingAs($this->superAdmin);
            $this->category = ProductCategory::factory()->create();
        });

        it('says how many products a category in use has', function () {
            Product::factory()->create(['category_id' => $this->category->id, 'branch_id' => $this->branch->id]);

            $this->delete(route('product-categories.destroy', $this->category))->assertSessionHasErrors('product_category');

            expect(session('errors')->first('product_category'))->toContain('العدد: 1')
                ->and($this->category->fresh())->not->toBeNull();
        });

        it('keeps a soft-deleted product row instead of cascading over it', function () {
            $product = Product::factory()->create(['category_id' => $this->category->id, 'branch_id' => $this->branch->id]);
            $product->delete();
            $product->master->delete();

            $this->delete(route('product-categories.destroy', $this->category))->assertSessionHasErrors('product_category');

            expect(session('errors')->first('product_category'))->toContain('محذوفة سابقاً');
            $this->assertSoftDeleted($product);
        });

        it('refuses a category held only by a card without branches, not with a 500', function () {
            ProductMaster::create([
                'name' => 'بطاقة', 'category_id' => $this->category->id, 'unit_id' => ProductUnit::factory()->create()->id,
            ]);

            $this->delete(route('product-categories.destroy', $this->category))->assertSessionHasErrors('product_category');
        });

        it('moves the products to a chosen category, then deletes it (super admin only)', function () {
            $product = Product::factory()->create(['category_id' => $this->category->id, 'branch_id' => $this->branch->id]);
            $trashed = Product::factory()->create(['category_id' => $this->category->id, 'branch_id' => $this->branch->id]);
            $trashed->delete();
            $target = ProductCategory::factory()->create();
            $move = ['target_id' => $target->id, 'source_ids' => [$this->category->id]];

            $this->get(route('product-categories.index'))
                ->assertInertia(fn ($page) => $page->where('moveTargets', fn ($rows) => collect($rows)->pluck('id')->contains($target->id)));
            $this->actingAs($this->branchAdmin)->get(route('product-categories.index'))
                ->assertInertia(fn ($page) => $page->where('moveTargets', null));
            $this->post(route('product-categories.merge'), $move)->assertForbidden();

            $this->actingAs($this->superAdmin)->post(route('product-categories.merge'), $move)->assertSessionHasNoErrors();

            $this->assertModelMissing($this->category);
            expect($product->fresh()->category_id)->toBe($target->id)
                ->and(Product::withTrashed()->find($trashed->id)->category_id)->toBe($target->id);
        });

        it('lets the super admin delete an unused general category, and not a branch admin', function () {
            $this->actingAs($this->branchAdmin)->delete(route('product-categories.destroy', $this->category))->assertForbidden();
            $this->actingAs($this->superAdmin)->delete(route('product-categories.destroy', $this->category))->assertSessionHasNoErrors();

            $this->assertModelMissing($this->category);
        });
    });

    // ── AUTHORIZATION ──────────────────────────────────────────────

    it('prevents accountant from creating product categories', function () {
        $accountant = User::factory()->create(['branch_id' => Branch::factory()]);
        $accountant->addRole('accountant');
        $this->actingAs($accountant);

        $this->post(route('product-categories.store'), ['name' => 'فئة جديدة'])
            ->assertForbidden();
    });

    // ── Task 237: categories for one branch or several ──────────────────────────

    describe('branch scope', function () {
        beforeEach(function () {
            $this->otherBranch = Branch::factory()->create();
            $this->thirdBranch = Branch::factory()->create();
            $this->superAdmin = User::factory()->create();
            $this->superAdmin->addRole('super-admin');
        });

        it('lets the super-admin scope a category to two branches at once', function () {
            $this->actingAs($this->superAdmin)
                ->post(route('product-categories.store'), ['name' => 'دروع', 'branch_ids' => [$this->branch->id, $this->otherBranch->id]])
                ->assertSessionHasNoErrors();

            $category = ProductCategory::firstWhere('name', 'دروع');
            expect(collect($category->branchIds())->sort()->values()->all())->toBe([$this->branch->id, $this->otherBranch->id]);

            // The first branch sees it in the product options, and a third branch neither sees it
            // nor has the server accept its id from it.
            $this->actingAs($this->branchAdmin)->get(route('inventory.products.index'))
                ->assertInertia(fn ($page) => $page->where('categories', fn ($rows) => collect($rows)->pluck('id')->contains($category->id)));

            $thirdAdmin = User::factory()->create();
            $thirdAdmin->addRole('branch-admin');
            $this->thirdBranch->update(['owner_id' => $thirdAdmin->id]);
            $thirdAdmin->update(['branch_id' => $this->thirdBranch->id]);

            $this->actingAs($thirdAdmin)->get(route('inventory.products.index'))
                ->assertInertia(fn ($page) => $page->where('categories', fn ($rows) => ! collect($rows)->pluck('id')->contains($category->id)));
            $this->post(route('inventory.products.store'), [
                'name' => 'درع', 'category_id' => $category->id, 'unit_id' => ProductUnit::factory()->create()->id,
                'cost_price' => 1, 'selling_price' => 2,
            ])->assertSessionHasErrors('category_id');
        });

        it('refuses narrowing a category whose products sit in a branch outside the scope', function () {
            $category = ProductCategory::factory()->create(['name' => 'قرطاسية']);
            Product::factory()->create(['category_id' => $category->id, 'branch_id' => $this->otherBranch->id]);

            $this->actingAs($this->superAdmin)
                ->put(route('product-categories.update', $category), ['name' => 'قرطاسية', 'branch_ids' => [$this->branch->id]])
                ->assertSessionHasErrors(['branch_ids' => 'لها منتجات في: '.$this->otherBranch->name.' — أضِفها إلى النطاق أو اتركها عامة.']);

            $this->put(route('product-categories.update', $category), ['name' => 'قرطاسية', 'branch_ids' => [$this->branch->id, $this->otherBranch->id]])
                ->assertSessionHasNoErrors();
        });

        it('lets a branch admin edit only a category of their own branch', function () {
            $global = ProductCategory::factory()->create();
            $shared = ProductCategory::factory()->forBranches($this->branch->id, $this->otherBranch->id)->create();
            $mine = ProductCategory::factory()->forBranches($this->branch->id)->create();

            $this->put(route('product-categories.update', $global), ['name' => 'x'])->assertForbidden();
            $this->put(route('product-categories.update', $shared), ['name' => 'y'])->assertForbidden();
            $this->patch(route('product-categories.toggle-status', $shared))->assertForbidden();
            $this->put(route('product-categories.update', $mine), ['name' => 'z', 'branch_ids' => [$this->otherBranch->id]])
                ->assertSessionHasNoErrors();

            // branch_ids from a branch manager are ignored.
            expect($mine->fresh()->branchIds())->toBe([$this->branch->id]);
        });

        it('keeps a name unique only where two scopes meet', function () {
            ProductCategory::factory()->forBranches($this->otherBranch->id)->create(['name' => 'أحبار']);

            // Another, separate branch: allowed.
            $this->post(route('product-categories.store'), ['name' => 'أحبار'])->assertSessionHasNoErrors();

            // A general one with the same name collides with both.
            $this->actingAs($this->superAdmin)
                ->post(route('product-categories.store'), ['name' => 'أحبار', 'branch_ids' => []])
                ->assertSessionHasErrors('name');
        });
    });
});
