<?php

use App\Models\BdExpectedRfq;
use App\Models\BdExpectedRfqVersion;
use App\Models\Rfq;
use App\Models\Setting;
use App\Models\User;
use App\PerformanceReports;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    foreach ([...Rfq::WORKFLOW_ROLES, 'Admin', 'HR Executive'] as $role) {
        Role::findOrCreate($role);
    }

    test()->travelTo(CarbonImmutable::parse('2027-01-20 12:00', Setting::DEFAULT_TIMEZONE));
});

/**
 * Someone in Business Development called $name.
 */
function businessDeveloper(string $name): User
{
    return tap(userWithRole('Business Development'))->update(['name' => $name]);
}

/**
 * An RFQ $closer closed as Completed at $at ("Y-m-d H:i" in Colombo), created
 * on $createdAt.
 */
function rfqClosedBy(User $closer, string $at, string $createdAt = '2027-01-02 09:00'): Rfq
{
    return Rfq::factory()->create([
        'created_by' => $closer->id,
        'created_at' => CarbonImmutable::parse($createdAt, Setting::DEFAULT_TIMEZONE)->utc(),
        'status' => 'Completed',
        'stage' => 'closed',
        'bd_closed_by' => $closer->id,
        'bd_closed_at' => CarbonImmutable::parse($at, Setting::DEFAULT_TIMEZONE)->utc(),
    ]);
}

/**
 * Marketing · Productivity's rows as $viewer sees them, by name, and the rest.
 *
 * @param  array<string, mixed>  $query
 * @return array<string, mixed>
 */
function productivityReport(User $viewer, array $query = []): array
{
    $response = test()->actingAs($viewer)->get(route('admin.reports.marketing-productivity', $query))->assertOk();

    return [
        'rows' => $response->viewData('rows')->keyBy(fn (array $row) => $row['user']->name)->map(fn (array $row) => collect($row)->except('user')->all())->all(),
        'total' => $response->viewData('total'),
        'month' => $response->viewData('month'),
        'canSet' => $response->viewData('canSet'),
        'response' => $response,
    ];
}

it('sets each business developer\'s expected RFQs for the month against the RFQs they closed in it', function () {
    $ayesha = businessDeveloper('Ayesha Silva');
    $bimal = businessDeveloper('Bimal Fernando');
    // Her usual 10 a month since December, but 8 for December alone.
    BdExpectedRfqVersion::factory()->create(['user_id' => $ayesha->id, 'starts_month' => '2026-12', 'expected_rfqs' => 10]);
    BdExpectedRfq::factory()->create(['user_id' => $ayesha->id, 'month' => '2026-12', 'expected_rfqs' => 8]);

    // Closed in January in Colombo — one created back in December, one just after midnight on the 1st.
    rfqClosedBy($ayesha, '2027-01-05 10:00', createdAt: '2026-12-10 09:00');
    rfqClosedBy($ayesha, '2027-01-01 00:30', createdAt: '2026-12-31 09:00');
    rfqClosedBy($ayesha, '2027-01-19 16:00');
    rfqClosedBy($ayesha, '2027-01-20 11:00');
    rfqClosedBy($bimal, '2027-01-08 10:00');
    rfqClosedBy($bimal, '2027-01-09 10:00');
    // Closed in December, just before midnight in Colombo; and one that isn't closed.
    rfqClosedBy($ayesha, '2026-12-31 23:30', createdAt: '2026-12-01 09:00');
    Rfq::factory()->create(['created_by' => $ayesha->id, 'status' => 'Pending']);

    ['rows' => $rows, 'total' => $total, 'month' => $month, 'canSet' => $canSet] = productivityReport(userWithRole('Admin'));

    expect($month)->toBe('2027-01')
        ->and($canSet)->toBeTrue()
        ->and($rows['Ayesha Silva'])->toBe(['monthOnly' => null, 'usual' => 10, 'expected' => 10, 'closed' => 4, 'achieved' => 40.0, 'left' => 6])
        ->and($rows['Bimal Fernando'])->toBe(['monthOnly' => null, 'usual' => null, 'expected' => null, 'closed' => 2, 'achieved' => null, 'left' => null])
        // Bimal's two, with no expected count, are in the closed total but not in its Achieved.
        ->and($total)->toBe(['closed' => 6, 'expected' => 10, 'achieved' => 40.0, 'left' => 6, 'closedOfExpected' => 4]);

    // December, the whole month: the one closed on the 31st.
    ['rows' => $december] = productivityReport(userWithRole('Admin'), ['month' => '2026-12']);

    expect($december['Ayesha Silva'])->toMatchArray(['monthOnly' => 8, 'usual' => 10, 'expected' => 8, 'closed' => 1, 'achieved' => 12.5, 'left' => 7]);
});

it('lets an Admin give a single month a count of its own, in place of the usual one', function () {
    $admin = userWithRole('Admin');
    $ayesha = businessDeveloper('Ayesha Silva');
    $bimal = businessDeveloper('Bimal Fernando');
    $sourcing = userWithRole('Sourcing');
    BdExpectedRfqVersion::factory()->create(['user_id' => $ayesha->id, 'starts_month' => '2027-01', 'expected_rfqs' => 10]);
    $save = fn (array $expected, string $month = '2027-02') => test()->actingAs($admin)
        ->put(route('admin.reports.marketing-productivity.update'), ['month' => $month, 'expected' => $expected]);

    // February alone, set ahead; someone outside Business Development is left alone.
    $save([$ayesha->id => '12', $bimal->id => '', $sourcing->id => '5'])
        ->assertRedirect(route('admin.reports.marketing-productivity', ['month' => '2027-02']))
        ->assertSessionHas('status', 'Expected RFQs for February 2027 saved.');

    expect(BdExpectedRfq::query()->get(['user_id', 'month', 'expected_rfqs', 'set_by'])->toArray())
        ->toBe([['user_id' => $ayesha->id, 'month' => '2027-02', 'expected_rfqs' => 12, 'set_by' => $admin->id]]);

    ['rows' => $rows, 'response' => $response] = productivityReport($admin, ['month' => '2027-02']);
    expect($rows['Ayesha Silva'])->toMatchArray(['monthOnly' => 12, 'usual' => 10, 'expected' => 12])
        ->and($rows['Bimal Fernando'])->toMatchArray(['monthOnly' => null, 'usual' => null, 'expected' => null]);
    $response->assertSee('name="expected['.$ayesha->id.']"', false)->assertSee('placeholder="10"', false)->assertSee('Save expected RFQs');

    // March carries on with her usual count.
    expect(productivityReport($admin, ['month' => '2027-03'])['rows']['Ayesha Silva'])->toMatchArray(['monthOnly' => null, 'expected' => 10]);

    // Her usual count again, or a blank, takes February's own away.
    $save([$ayesha->id => '10', $bimal->id => '7']);

    expect(BdExpectedRfq::query()->pluck('expected_rfqs', 'user_id')->all())->toBe([$bimal->id => 7])
        ->and(productivityReport($admin, ['month' => '2027-02'])['rows']['Ayesha Silva'])->toMatchArray(['monthOnly' => null, 'expected' => 10]);

    // A month more than a year ahead, or a count that isn't a whole number, isn't saved.
    $save([$bimal->id => '3'], '2028-02')->assertSessionHasErrorsIn('productivity', ['month']);
    $save([$bimal->id => '2.5'])->assertSessionHasErrorsIn('productivity', ['expected.'.$bimal->id]);

    expect(BdExpectedRfq::query()->pluck('expected_rfqs', 'user_id')->all())->toBe([$bimal->id => 7]);
});

it('shows the report to those with the performance reports, and lets only those with the permission set counts', function () {
    $ayesha = businessDeveloper('Ayesha Silva');
    BdExpectedRfq::factory()->create(['user_id' => $ayesha->id, 'month' => '2027-01', 'expected_rfqs' => 10]);
    $hr = userWithRole('HR Executive');

    ['rows' => $rows, 'canSet' => $canSet, 'response' => $response] = productivityReport($hr);

    expect($canSet)->toBeFalse()
        ->and($rows['Ayesha Silva']['expected'])->toBe(10);
    $response->assertDontSee('name="expected['.$ayesha->id.']"', false)->assertDontSee('Save expected RFQs');

    $this->actingAs($hr)
        ->put(route('admin.reports.marketing-productivity.update'), ['month' => '2027-01', 'expected' => [$ayesha->id => '3']])
        ->assertForbidden();
    $this->actingAs($ayesha)->get(route('admin.reports.marketing-productivity'))->assertForbidden();

    expect(BdExpectedRfq::query()->value('expected_rfqs'))->toBe(10);
});

it('shows a business developer their productivity this month and over the last six months on their dashboard', function () {
    $ayesha = businessDeveloper('Ayesha Silva');
    BdExpectedRfq::factory()->create(['user_id' => $ayesha->id, 'month' => '2027-01', 'expected_rfqs' => 10]);
    BdExpectedRfqVersion::factory()->create(['user_id' => $ayesha->id, 'starts_month' => '2026-11', 'expected_rfqs' => 4]);
    rfqClosedBy($ayesha, '2027-01-05 10:00');
    rfqClosedBy($ayesha, '2027-01-06 10:00');
    rfqClosedBy($ayesha, '2026-11-20 10:00', createdAt: '2026-11-02 09:00');
    rfqClosedBy($ayesha, '2026-11-21 10:00', createdAt: '2026-11-02 09:00');
    rfqClosedBy($ayesha, '2026-11-22 10:00', createdAt: '2026-11-02 09:00');
    rfqClosedBy($ayesha, '2026-11-23 10:00', createdAt: '2026-11-02 09:00');
    rfqClosedBy($ayesha, '2026-11-24 10:00', createdAt: '2026-11-02 09:00');
    // Another's doesn't count, nor does one before the six months.
    rfqClosedBy(businessDeveloper('Bimal Fernando'), '2027-01-07 10:00');
    rfqClosedBy($ayesha, '2026-07-31 10:00', createdAt: '2026-07-01 09:00');

    $response = $this->actingAs($ayesha)->get(route('admin.dashboard'))->assertOk();
    $productivity = $response->viewData('productivity');

    expect($productivity['thisMonth'])->toBe(['expected' => 10, 'closed' => 2, 'achieved' => 20.0, 'left' => 8])
        ->and(array_keys($productivity['months']))->toBe(['2026-08', '2026-09', '2026-10', '2026-11', '2026-12', '2027-01'])
        ->and($productivity['months']['2026-11'])->toBe(['expected' => 4, 'closed' => 5, 'achieved' => 125.0, 'left' => 0])
        // December carries on with November's usual count; October was before it.
        ->and($productivity['months']['2026-12'])->toBe(['expected' => 4, 'closed' => 0, 'achieved' => 0.0, 'left' => 4])
        ->and($productivity['months']['2026-10'])->toBe(['expected' => null, 'closed' => 0, 'achieved' => null, 'left' => null]);

    $response->assertSee('data-bd-productivity', false)
        ->assertSee('Expected this month')
        ->assertSee('20.00%')
        ->assertSee('id="bdProductivityChart"', false);
});

describe('on their user page and the Add/Edit user form', function () {
    beforeEach(function () {
        Notification::fake();
        foreach (['users.view', 'users.create', 'users.edit'] as $permission) {
            Role::findByName('Admin')->givePermissionTo(Permission::findOrCreate($permission));
        }
    });

    it('lets an Admin give someone new in Business Development their usual count a month, from this month on', function () {
        $admin = userWithRole('Admin');
        $add = fn (string $email, array $roles, string $expected) => test()->actingAs($admin)->from(route('admin.users.index'))
            ->post(route('admin.users.store'), ['name' => 'New '.$email, 'email' => $email, 'roles' => $roles, 'sign_in' => 'email_link', 'bd_expected_rfqs' => $expected]);

        $add('ayesha@company.lk', ['Business Development'], '20')->assertSessionHasNoErrors();
        $ayesha = User::query()->where('email', 'ayesha@company.lk')->sole();

        expect(BdExpectedRfqVersion::query()->sole()->only(['user_id', 'expected_rfqs', 'starts_month', 'set_by']))
            ->toBe(['user_id' => $ayesha->id, 'expected_rfqs' => 20, 'starts_month' => '2027-01', 'set_by' => $admin->id]);

        // Only someone in Business Development has one; a blank saves nothing.
        $add('dilini@company.lk', ['Data Entry'], '20')->assertSessionHasNoErrors();
        $add('bimal@company.lk', ['Business Development'], '')->assertSessionHasNoErrors();
        $add('bad@company.lk', ['Business Development'], '-2')->assertSessionHasErrorsIn('create', ['bd_expected_rfqs']);
        expect(BdExpectedRfqVersion::query()->count())->toBe(1);

        // It counts every month from January on, not before.
        $monthsOf = fn (array $months) => (new PerformanceReports)->marketingProductivity(collect([$ayesha]), $months)[$ayesha->id];
        expect(array_column($monthsOf(['2026-12', '2027-01', '2027-06']), 'expected'))->toBe([null, 20, 20]);

        test()->actingAs($admin)->get(route('admin.users.index'))->assertOk()
            ->assertSee('id="create-bd_expected_rfqs"', false)
            ->assertSee('data-shown-for-roles="business-development"', false)
            ->assertSee('data-bd-expected-rfqs="20"', false);
    });

    it('changes it from this month when edited, keeping earlier months\' count, and adds nothing when it\'s the same', function () {
        $admin = userWithRole('Admin');
        $ayesha = businessDeveloper('Ayesha Silva');
        BdExpectedRfqVersion::factory()->create(['user_id' => $ayesha->id, 'starts_month' => '2026-10', 'expected_rfqs' => 20]);
        $edit = fn (string $expected) => test()->actingAs($admin)->from(route('admin.users.show', $ayesha))
            ->put(route('admin.users.update', $ayesha), ['name' => 'Ayesha Silva', 'email' => $ayesha->email, 'roles' => ['Business Development'], 'bd_expected_rfqs' => $expected]);

        test()->actingAs($admin)->get(route('admin.users.show', $ayesha))->assertOk()
            ->assertSee('data-bd-expected-rfqs="20"', false)
            ->assertSee('id="edit-bd_expected_rfqs"', false);

        $edit('20')->assertSessionHasNoErrors();
        expect(BdExpectedRfqVersion::query()->count())->toBe(1);

        $edit('25')->assertSessionHasNoErrors();
        $monthsOf = fn (array $months) => (new PerformanceReports)->marketingProductivity(collect([$ayesha]), $months)[$ayesha->id];
        expect(BdExpectedRfqVersion::query()->count())->toBe(2)
            ->and(array_column($monthsOf(['2026-11', '2026-12', '2027-01', '2027-02']), 'expected'))->toBe([20, 20, 25, 25]);

        // Changed again the same month: this month's changes in place.
        $edit('')->assertSessionHasNoErrors();
        expect(BdExpectedRfqVersion::query()->count())->toBe(2)
            ->and(array_column($monthsOf(['2026-12', '2027-01']), 'expected'))->toBe([20, null]);
    });

    it('is set on their page\'s Expected RFQs a month card, by those with the permission only', function () {
        $admin = userWithRole('Admin');
        $ayesha = businessDeveloper('Ayesha Silva');
        BdExpectedRfq::factory()->create(['user_id' => $ayesha->id, 'month' => '2026-12', 'expected_rfqs' => 6]);
        rfqClosedBy($ayesha, '2027-01-05 10:00');
        rfqClosedBy($ayesha, '2027-01-06 10:00');

        $this->actingAs($admin)->patch(route('admin.users.bd-expected-rfqs', $ayesha), ['bd_expected_rfqs' => '8'])
            ->assertRedirect(route('admin.users.show', $ayesha))
            ->assertSessionHas('status', 'Ayesha Silva is expected to close 8 RFQs a month, from this month on.');

        $page = $this->actingAs($admin)->get(route('admin.users.show', $ayesha))->assertOk();
        expect($page->viewData('currentBdExpectedRfqs'))->toBe(8)
            ->and($page->viewData('bdProductivity')['2027-01'])->toBe(['expected' => 8, 'closed' => 2, 'achieved' => 25.0, 'left' => 6, 'monthOnly' => false])
            ->and($page->viewData('bdProductivity')['2026-12'])->toMatchArray(['expected' => 6, 'monthOnly' => true]);
        $page->assertSee('Expected RFQs a month')->assertSee('name="bd_expected_rfqs"', false)->assertSee('This month only');

        // HR Executive sees it but can't change it; someone outside Business Development has none.
        Role::findByName('HR Executive')->givePermissionTo(Permission::findOrCreate('users.view'));
        $hr = userWithRole('HR Executive');
        $this->actingAs($hr)->get(route('admin.users.show', $ayesha))->assertOk()
            ->assertSee('8 a month')
            ->assertDontSee('name="bd_expected_rfqs"', false);
        $this->actingAs($hr)->patch(route('admin.users.bd-expected-rfqs', $ayesha), ['bd_expected_rfqs' => '3'])->assertForbidden();
        $this->actingAs($admin)->patch(route('admin.users.bd-expected-rfqs', userWithRole('Sourcing')), ['bd_expected_rfqs' => '3'])->assertStatus(422);

        expect(BdExpectedRfqVersion::query()->pluck('expected_rfqs')->all())->toBe([8]);
    });
});
