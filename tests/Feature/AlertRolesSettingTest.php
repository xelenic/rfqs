<?php

use App\Models\Rfq;
use App\Models\Role as AppRole;
use App\Models\Setting;
use App\Notifications\DataEntryIdle;
use App\Notifications\DataEntryPaused;
use App\Notifications\GmAssistantIdle;
use App\Notifications\LineItemsDiscrepancy;
use App\Notifications\RfqRequestSubmitted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Spatie\Permission\Models\Role;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    foreach ([...Rfq::WORKFLOW_ROLES, 'Admin', 'Operation Assistant Trainee'] as $role) {
        Role::findOrCreate($role);
    }
});

/**
 * The id of the role the code calls $role.
 */
function alertRoleId(string $role): int
{
    return AppRole::findBySlug(AppRole::slugFor($role))->id;
}

it('sends each alert to the roles it always went to, until an Admin changes it', function () {
    expect(Setting::alertRoles())->toBe([
        LineItemsDiscrepancy::ALERT => ['hbds-operations', 'operation-assistant-trainee', 'general-manager'],
        DataEntryPaused::ALERT => ['hbds-operations', 'operation-assistant-trainee', 'general-manager'],
        DataEntryIdle::ALERT => ['hbds-operations', 'operation-assistant-trainee', 'admin'],
        GmAssistantIdle::ALERT => ['hbds-operations', 'operation-assistant-trainee', 'admin'],
        RfqRequestSubmitted::ALERT => ['hbds-operations', 'operation-assistant-trainee'],
    ]);
});

it('shows an Admin a switch for each role and alert, on where it goes now', function () {
    $html = test()->actingAs(userWithRole('Admin'))->get(route('admin.settings.edit', ['tab' => 'notifications']))->assertOk()
        ->assertSee('action="'.route('admin.settings.alert-roles').'"', false)
        ->assertSee('Line item count mismatch')
        ->assertSee('Data Entry paused')
        ->assertSee('Data Entry idle')
        ->assertSee('GM Assistant idle')
        ->assertSee('Sourcing asked for more RFQs')
        ->getContent();

    $generalManager = alertRoleId('General Manager');
    $sourcing = alertRoleId('Sourcing');

    expect($html)->toMatch('/id="alert-line_items_discrepancy-'.$generalManager.'"\s+checked/')
        ->and($html)->toMatch('/id="alert-data_entry_paused-'.$generalManager.'"\s+checked/')
        ->and($html)->not->toMatch('/id="alert-data_entry_idle-'.$generalManager.'"\s+checked/')
        ->and($html)->not->toMatch('/id="alert-line_items_discrepancy-'.$sourcing.'"\s+checked/');
});

it('saves which roles get each alert, by slug — none ticked is none', function () {
    test()->actingAs(userWithRole('Admin'))->put(route('admin.settings.alert-roles'), ['alerts' => [
        LineItemsDiscrepancy::ALERT => [alertRoleId('HBDs Operations')],
        DataEntryPaused::ALERT => [alertRoleId('HBDs Operations'), alertRoleId('Admin')],
        DataEntryIdle::ALERT => [alertRoleId('Admin')],
    ]])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'Notifications saved.')
        ->assertSessionHas('settings_tab', 'notifications');

    expect(Setting::alertRoles())->toBe([
        LineItemsDiscrepancy::ALERT => ['hbds-operations'],
        DataEntryPaused::ALERT => ['admin', 'hbds-operations'],
        DataEntryIdle::ALERT => ['admin'],
        GmAssistantIdle::ALERT => [],
        RfqRequestSubmitted::ALERT => [],
    ]);
});

it('keeps a role\'s alerts when the role is renamed', function () {
    test()->actingAs(userWithRole('Admin'))->put(route('admin.settings.alert-roles'), ['alerts' => [
        LineItemsDiscrepancy::ALERT => [alertRoleId('General Manager')],
    ]]);

    AppRole::findBySlug('general-manager')->update(['name' => 'Managing Director']);
    $director = userWithRole('Managing Director');

    expect(Setting::alertRolesFor(LineItemsDiscrepancy::ALERT))->toBe(['general-manager'])
        ->and($director->receivesAlert(LineItemsDiscrepancy::ALERT))->toBeTrue()
        ->and(LineItemsDiscrepancy::recipients()->modelKeys())->toBe([$director->id]);
});

it('refuses a role that isn\'t there, and leaves the setting to an Admin', function () {
    test()->actingAs(userWithRole('Admin'))->put(route('admin.settings.alert-roles'), ['alerts' => [
        LineItemsDiscrepancy::ALERT => [999999],
    ]])->assertSessionHasErrorsIn('alert_roles', ['alerts.'.LineItemsDiscrepancy::ALERT.'.0']);

    test()->actingAs(userWithRole('HBDs Operations'))->put(route('admin.settings.alert-roles'), ['alerts' => []])
        ->assertForbidden();

    test()->actingAs(userWithRole('Sourcing'))->get(route('admin.settings.edit'))
        ->assertDontSee('action="'.route('admin.settings.alert-roles').'"', false);

    expect(Setting::get('alert_roles'))->toBeNull();
});

it('offers the Data Entry idle alerts preference only where that alert is switched on', function () {
    $generalManager = userWithRole('General Manager');
    $admin = userWithRole('Admin');

    test()->actingAs($generalManager)->get(route('admin.settings.edit'))->assertDontSee('Data Entry idle alerts');

    Setting::putAlertRoles([DataEntryIdle::ALERT => ['general-manager']] + Setting::alertRoles());

    test()->actingAs($generalManager)->get(route('admin.settings.edit'))->assertSee('Data Entry idle alerts');
    test()->actingAs($admin)->get(route('admin.settings.edit'))->assertDontSee('Data Entry idle alerts');
});
