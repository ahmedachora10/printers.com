<?php

use App\Enums\Roles;
use App\Models\Branch;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;

test('guests are redirected to the login page', function () {
    $this->get('/dashboard')->assertRedirect('/login');
});

test('authenticated users can visit the dashboard', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create(['branch_id' => Branch::factory()->create()->id]);
    $user->addRole(Roles::EMPLOYEE->value);
    $this->actingAs($user);

    $this->get('/dashboard')->assertOk();
});
