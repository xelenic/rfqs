<?php

use App\Models\Rfq;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    foreach ([...Rfq::WORKFLOW_ROLES, 'Admin', 'HR Executive', 'Operation Assistant Trainee'] as $role) {
        Role::findOrCreate($role);
    }

    dataEntryClock('2026-12-18 09:00');
});

/**
 * Travels to $at ("Y-m-d H:i") in the working hours' time zone.
 */
function dataEntryClock(string $at): void
{
    test()->travelTo(CarbonImmutable::parse($at, Setting::DEFAULT_TIMEZONE));
}

function dataEntryStaff(string $role, string $name): User
{
    return tap(userWithRole($role))->update(['name' => $name]);
}

/**
 * RFQ $number in $parts parts of $holder's, each sent to finalize by $enteredBy.
 */
function enteredBy(string $number, User $enteredBy, User $holder, int $parts = 1): Rfq
{
    $rfq = splitAmong(Rfq::factory()->create(['rfq_number' => $number, 'wc_number' => 'WC0305', 'subject' => 'Chinaware']), array_fill(1, $parts, $holder));

    foreach (range(1, $parts) as $part) {
        $rfq->refresh()->completeSourcingPart($part);
        $rfq->refresh()->completeDataEntryPart($part, $enteredBy);
    }

    return $rfq->refresh();
}

/**
 * The report as $viewer sees it.
 *
 * @param  array<string, mixed>  $query
 * @return array<string, mixed>
 */
function dataEntryRejectionsFor(User $viewer, array $query = []): array
{
    return test()->actingAs($viewer)->get(route('admin.reports.data-entry-rejections', $query))->assertOk()->viewData('report');
}

it('is for those with the performance reports, in their tabs and sidebars', function () {
    $url = route('admin.reports.data-entry-rejections');

    foreach (['Admin', 'HBDs Operations', 'Operation Assistant Trainee', 'HR Executive'] as $role) {
        $viewer = userWithRole($role);
        test()->actingAs($viewer)->get($url)->assertOk();
        test()->actingAs($viewer)->get(route('admin.reports.data-entry-daily'))->assertOk()->assertSee('href="'.$url.'"', false);
    }

    foreach (['General Manager', 'GMs Operations', 'Head of Business Development', 'Business Development', 'Sourcing', 'Data Entry'] as $role) {
        test()->actingAs(userWithRole($role))->get($url)->assertForbidden();
        test()->actingAs(userWithRole($role))->get(route('admin.dashboard'))->assertOk()->assertDontSee($url);
    }
});

it('lists what Sourcing rejected to Data Entry, latest first, with who entered it, who rejected it and why', function () {
    $riley = dataEntryStaff('Sourcing', 'Riley Chen');
    $morgan = dataEntryStaff('Data Entry', 'Morgan Ito');
    $sam = dataEntryStaff('Data Entry', 'Sam Rivera');
    $split = enteredBy('RFQ1808', $morgan, $riley, parts: 2);
    $whole = enteredBy('RFQ1858', $sam, $riley);

    $split->returnToDataEntry(1, 'Wrong currency', asReject: true);
    dataEntryClock('2026-12-18 10:00');
    $whole->returnToDataEntry(1, 'Two lines are missing', asReject: true);
    dataEntryClock('2026-12-18 11:00');
    $split->refresh()->completeDataEntryPart(1, $morgan);
    $split->refresh()->returnToDataEntry(1, 'Delivery charge is wrong', asReject: true);
    $split->refresh()->completeDataEntryPart(1, $morgan);

    $report = dataEntryRejectionsFor(userWithRole('Admin'));
    expect($report['rows']->map(fn (array $row) => [$row['label'], $row['person']->name, $row['reason']])->all())->toBe([
        ['RFQ1808-P1 of P2', 'Morgan Ito', 'Delivery charge is wrong'],
        ['RFQ1858', 'Sam Rivera', 'Two lines are missing'],
        ['RFQ1808-P1 of P2', 'Morgan Ito', 'Wrong currency'],
    ])->and($report)->toMatchArray(['rejections' => 3, 'rfqs' => 2]);

    test()->actingAs(userWithRole('HBDs Operations'))->get(route('admin.reports.data-entry-rejections'))
        ->assertSee('3 rejections of 2 RFQs')
        ->assertSeeInOrder(['Morgan Ito: 2', 'Sam Rivera: 1'])
        ->assertSeeInOrder(['RFQ1808-P1 of P2', 'Back with Sourcing', 'RFQ1858', 'Chinaware', 'WC0305', 'Two lines are missing', 'Dec 18, 2026 10:00 AM', 'Sam Rivera', 'Riley Chen', 'Still with Data Entry']);
});

it('leaves out Returns, and what a reviewer sent back to Data Entry', function () {
    $riley = userWithRole('Sourcing');
    $morgan = userWithRole('Data Entry');
    enteredBy('RFQ1', $morgan, $riley)->returnToDataEntry(1, 'The customer added a line');

    $reviewed = enteredBy('RFQ2', $morgan, $riley);
    $reviewed->finalizePart(1);
    $reviewed->refresh()->rejectPartToStage(1, 'data_entry', 'Totals are off', userWithRole('HBDs Operations'), 'senior_ops_review');

    expect(dataEntryRejectionsFor(userWithRole('Admin'))['rows'])->toBeEmpty();
    test()->actingAs(userWithRole('Admin'))->get(route('admin.reports.data-entry-rejections'))->assertSee('No RFQs were rejected to Data Entry in these dates.');
});

it('gives the RFQs rejected as a percentage of those Data Entry completed, for everyone or who\'s picked', function () {
    $admin = userWithRole('Admin');
    $riley = userWithRole('Sourcing');
    [$morgan, $sam] = [userWithRole('Data Entry'), userWithRole('Data Entry')];
    $figures = fn (array $query = []) => collect(dataEntryRejectionsFor($admin, $query))->only(['rejections', 'rfqs', 'completed', 'rate'])->all();

    // Not yet corrected, with nothing completed: no percentage to give.
    $rejected = enteredBy('RFQ1', $morgan, $riley);
    $rejected->returnToDataEntry(1, 'Wrong currency', asReject: true);
    expect($figures())->toBe(['rejections' => 1, 'rfqs' => 1, 'completed' => 0, 'rate' => null]);

    $rejected->refresh()->completeDataEntryPart(1, $morgan);
    enteredBy('RFQ2', $morgan, $riley, parts: 2);
    enteredBy('RFQ3', $sam, $riley);

    expect($figures())->toBe(['rejections' => 1, 'rfqs' => 1, 'completed' => 3, 'rate' => 33.33])
        ->and($figures(['people' => [$morgan->id]]))->toBe(['rejections' => 1, 'rfqs' => 1, 'completed' => 2, 'rate' => 50.0])
        ->and($figures(['people' => [$sam->id]]))->toBe(['rejections' => 0, 'rfqs' => 0, 'completed' => 1, 'rate' => 0.0]);

    test()->actingAs($admin)->get(route('admin.reports.data-entry-rejections'))->assertSeeInOrder(['Total rejected RFQs', 'RFQ rejection percentage', '33.33%', '1 ÷ 3 × 100']);
});

it('covers this month by default and any dates asked for, by the business day', function () {
    $admin = userWithRole('Admin');
    $riley = userWithRole('Sourcing');
    $morgan = userWithRole('Data Entry');

    foreach (['RFQ1' => '2026-11-30 23:50', 'RFQ2' => '2026-12-01 00:10'] as $number => $at) {
        dataEntryClock($at);
        enteredBy($number, $morgan, $riley)->returnToDataEntry(1, 'Wrong', asReject: true);
    }
    dataEntryClock('2026-12-18 09:00');

    expect(dataEntryRejectionsFor($admin)['rows']->pluck('label')->all())->toBe(['RFQ2'])
        ->and(dataEntryRejectionsFor($admin, ['from' => '2026-11-30', 'to' => '2026-11-30'])['rows']->pluck('label')->all())->toBe(['RFQ1']);
});
