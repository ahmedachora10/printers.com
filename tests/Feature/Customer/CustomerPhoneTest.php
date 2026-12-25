<?php

use App\Enums\Roles;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// The mobile without spaces: Saudi 05XXXXXXXX and international +country code; unified on input.
describe('Customer phone', function () {
    it('normalizes every way a phone gets typed', function (?string $input, ?string $expected) {
        expect(Customer::normalizePhone($input))->toBe($expected);
    })->with([
        'spaces + 966' => ['+966 55 172 8069', '0551728069'],
        '00966' => ['00966551728069', '0551728069'],
        '966' => ['966551728069', '0551728069'],
        'no leading zero' => ['551728069', '0551728069'],
        'spaces and dashes' => ['055-172 8069', '0551728069'],
        'arabic digits' => ['٠٥٥١٧٢٨٠٦٩', '0551728069'],
        'pasted RTL mark' => ["\u{200F}0551728069", '0551728069'],
        'partial search term' => ['055 172', '055172'],
        'foreign with spaces' => ['+92 302 9216123', '+923029216123'],
        'foreign with 00' => ['0092 302 9216123', '+923029216123'],
        'saudi landline international' => ['+966 11 234 5678', '+966112345678'],
        'local landline untouched' => ['011 234 5678', '0112345678'],
        'empty' => ['', null],
        'null' => [null, null],
    ]);

    beforeEach(function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch = Branch::factory()->create(['owner_id' => $this->admin->id]);
        $this->admin->update(['branch_id' => $this->branch->id]);
    });

    it('stores phones without spaces, accepts foreign numbers, rejects numbers without a country code', function () {
        $payload = ['full_name' => 'عميل', 'customer_type' => 'individual'];

        $this->actingAs($this->admin)
            ->post(route('customers.store'), [...$payload, 'phone' => '+966 55 172 8069'])
            ->assertSessionHasNoErrors();
        expect(Customer::sole()->phone)->toBe('0551728069');

        // The same number in another format is a duplicate, not a new customer.
        $this->post(route('customers.store'), [...$payload, 'phone' => '055 172 8069'])
            ->assertSessionHasErrors('phone');

        $this->post(route('customers.store'), [...$payload, 'phone' => '+92 302 9216123'])
            ->assertSessionHasNoErrors();
        expect(Customer::where('phone', '+923029216123')->exists())->toBeTrue();

        // A number that is not a Saudi mobile and has no country code: it is not known which
        // country it is from.
        foreach (['0112345678', '923029216123'] as $phone) {
            $this->post(route('customers.store'), [...$payload, 'phone' => $phone])
                ->assertSessionHasErrors('phone');
        }
    });
});
