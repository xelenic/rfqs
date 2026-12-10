<?php

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();

    foreach (['users.view', 'users.create', 'users.edit', 'users.delete', 'users.deactivate'] as $permission) {
        Permission::findOrCreate($permission);
    }

    Role::findOrCreate('Admin')->givePermissionTo(Permission::all());
    Role::findOrCreate('Data Entry');
});

/**
 * $admin adds someone with $employeeNumber.
 */
function addWithEmployeeNumber(User $admin, ?string $employeeNumber, string $email = 'morgan@company.lk'): TestResponse
{
    return test()->actingAs($admin)->from(route('admin.users.index'))->post(route('admin.users.store'), [
        'name' => 'Morgan Perera',
        'email' => $email,
        'employee_number' => $employeeNumber,
        'roles' => ['Data Entry'],
    ]);
}

it('saves a three-digit employee number for a new user, and shows it', function () {
    $admin = userWithRole('Admin');

    addWithEmployeeNumber($admin, '007')->assertSessionHasNoErrors();

    $morgan = User::query()->where('email', 'morgan@company.lk')->sole();
    expect($morgan->employee_number)->toBe('007');

    test()->actingAs($admin)->get(route('admin.users.show', $morgan))->assertOk()->assertSee('Employee no. 007');
    test()->actingAs($admin)->get(route('admin.users.index', ['search' => '007']))->assertOk()->assertSee('Morgan Perera');
});

it('leaves the employee number optional', function () {
    addWithEmployeeNumber(userWithRole('Admin'), null)->assertSessionHasNoErrors();

    expect(User::query()->where('email', 'morgan@company.lk')->sole()->employee_number)->toBeNull();
});

it('refuses an employee number that isn\'t exactly three digits', function (string $employeeNumber) {
    addWithEmployeeNumber(userWithRole('Admin'), $employeeNumber)
        ->assertSessionHasErrorsIn('create', ['employee_number' => 'The employee number must be exactly 3 digits, like 007.']);

    expect(User::query()->where('email', 'morgan@company.lk')->exists())->toBeFalse();
})->with(['12', '1234', '12a', 'abc', '1.5', "123\n"]);

it('never gives two active users the same employee number', function () {
    $admin = userWithRole('Admin');
    $riley = User::factory()->create(['employee_number' => '042']);

    addWithEmployeeNumber($admin, '042')
        ->assertSessionHasErrorsIn('create', ['employee_number' => 'That employee number belongs to someone active already.']);

    $sam = User::factory()->create(['employee_number' => '043']);
    test()->actingAs($admin)->put(route('admin.users.update', $sam), ['name' => $sam->name, 'email' => $sam->email, 'employee_number' => '042'])
        ->assertSessionHasErrorsIn('edit', ['employee_number' => 'That employee number belongs to someone active already.']);
    expect($sam->refresh()->employee_number)->toBe('043');

    // Keeping one's own number is fine.
    test()->actingAs($admin)->put(route('admin.users.update', $riley), ['name' => 'Riley Silva', 'email' => $riley->email, 'employee_number' => '042'])
        ->assertSessionHasNoErrors();
    expect($riley->refresh()->name)->toBe('Riley Silva');
});

it('frees a deactivated user\'s employee number for someone new', function () {
    $admin = userWithRole('Admin');
    $riley = User::factory()->create(['employee_number' => '042']);

    test()->actingAs($admin)->patch(route('admin.users.deactivate', $riley))->assertSessionHas('status');

    addWithEmployeeNumber($admin, '042')->assertSessionHasNoErrors();
    expect(User::query()->where('email', 'morgan@company.lk')->sole()->employee_number)->toBe('042');

    $sam = User::factory()->create(['employee_number' => '043']);
    test()->actingAs($admin)->put(route('admin.users.update', $sam), ['name' => $sam->name, 'email' => $sam->email, 'employee_number' => '042'])
        ->assertSessionHasErrorsIn('edit', ['employee_number' => 'That employee number belongs to someone active already.']);
});

it('takes the number off someone reactivated when an active user has it now', function () {
    $admin = userWithRole('Admin');
    $riley = User::factory()->create(['employee_number' => '042', 'deactivated_at' => now()]);
    $morgan = User::factory()->create(['name' => 'Morgan Perera', 'employee_number' => '042']);

    test()->actingAs($admin)->patch(route('admin.users.activate', $riley))
        ->assertSessionHas('status', "Activated {$riley->name} — they can sign in again. Their employee number 042 now belongs to Morgan Perera, so give them a new one.");

    expect($riley->refresh()->isDeactivated())->toBeFalse()
        ->and($riley->employee_number)->toBeNull()
        ->and($morgan->refresh()->employee_number)->toBe('042');
});

it('keeps the number of someone reactivated when nobody active has it', function () {
    $admin = userWithRole('Admin');
    $riley = User::factory()->create(['employee_number' => '042', 'deactivated_at' => now()]);

    test()->actingAs($admin)->patch(route('admin.users.activate', $riley))
        ->assertSessionHas('status', "Activated {$riley->name} — they can sign in again.");

    expect($riley->refresh()->employee_number)->toBe('042');
});

/**
 * The names on the Users list $admin sees with $query, in order.
 *
 * @param  array<string, string>  $query
 * @return array<int, string>
 */
function listedNames(User $admin, array $query): array
{
    return test()->actingAs($admin)->get(route('admin.users.index', $query))->assertOk()
        ->viewData('users')->pluck('name')->all();
}

it('sorts the Users list by name, employee number or role, either way', function () {
    Role::findOrCreate('Sourcing');
    $admin = User::factory()->create(['name' => 'Ash Admin', 'employee_number' => '200'])->assignRole('Admin');
    User::factory()->create(['name' => 'Cleo Data', 'employee_number' => '010'])->assignRole('Data Entry');
    User::factory()->create(['name' => 'Bo Sourcing', 'employee_number' => '150'])->assignRole('Sourcing');
    User::factory()->create(['name' => 'Dev Nobody']);

    expect(listedNames($admin, ['sort' => 'name']))->toBe(['Ash Admin', 'Bo Sourcing', 'Cleo Data', 'Dev Nobody'])
        ->and(listedNames($admin, ['sort' => 'name', 'dir' => 'desc']))->toBe(['Dev Nobody', 'Cleo Data', 'Bo Sourcing', 'Ash Admin'])
        // Without a number, or without a role, last either way.
        ->and(listedNames($admin, ['sort' => 'employee_number']))->toBe(['Cleo Data', 'Bo Sourcing', 'Ash Admin', 'Dev Nobody'])
        ->and(listedNames($admin, ['sort' => 'employee_number', 'dir' => 'desc']))->toBe(['Ash Admin', 'Bo Sourcing', 'Cleo Data', 'Dev Nobody'])
        ->and(listedNames($admin, ['sort' => 'role']))->toBe(['Ash Admin', 'Cleo Data', 'Bo Sourcing', 'Dev Nobody'])
        ->and(listedNames($admin, ['sort' => 'role', 'dir' => 'desc']))->toBe(['Bo Sourcing', 'Cleo Data', 'Ash Admin', 'Dev Nobody']);
});

it('filters the Users list by employee number and by role', function () {
    Role::findOrCreate('Sourcing');
    $admin = User::factory()->create(['name' => 'Ash Admin'])->assignRole('Admin');
    User::factory()->create(['name' => 'Cleo Data', 'employee_number' => '041'])->assignRole('Data Entry');
    User::factory()->create(['name' => 'Bo Sourcing', 'employee_number' => '045'])->assignRole('Sourcing');
    User::factory()->create(['name' => 'Eli Sourcing', 'employee_number' => '140'])->assignRole('Sourcing');

    expect(listedNames($admin, ['employee_number' => '04', 'sort' => 'name']))->toBe(['Bo Sourcing', 'Cleo Data'])
        ->and(listedNames($admin, ['employee_number' => '140']))->toBe(['Eli Sourcing'])
        ->and(listedNames($admin, ['role' => (string) Role::findByName('Sourcing')->id, 'sort' => 'name']))->toBe(['Bo Sourcing', 'Eli Sourcing'])
        ->and(listedNames($admin, ['role' => (string) Role::findByName('Sourcing')->id, 'employee_number' => '04']))->toBe(['Bo Sourcing']);
});
