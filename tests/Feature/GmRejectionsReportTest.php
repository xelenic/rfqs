<?php

use App\Models\Rfq;
use App\Models\RfqComment;
use App\Models\RfqReturn;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    foreach ([...Rfq::WORKFLOW_ROLES, 'Admin', 'HR Executive', 'Operation Assistant Trainee'] as $role) {
        Role::findOrCreate($role);
    }

    rejectionClock('2026-12-08 09:00');
});

/**
 * Travels to $at ("Y-m-d H:i") in Colombo.
 */
function rejectionClock(string $at): void
{
    test()->travelTo(CarbonImmutable::parse($at, Setting::DEFAULT_TIMEZONE));
}

/**
 * Someone holding $role, called $name.
 */
function namedHolder(string $role, string $name): User
{
    return tap(userWithRole($role))->update(['name' => $name]);
}

/**
 * RFQ $number in $parts parts, each submitted by $submitter in GMs
 * Operations, so it's waiting on the General Manager.
 */
function submittedToGm(string $number, User $submitter, int $parts = 1): Rfq
{
    $rfq = splitAmong(Rfq::factory()->create(['rfq_number' => $number, 'wc_number' => 'WC0305', 'subject' => 'Chinaware']), array_fill(1, $parts, userWithRole('Sourcing')));

    foreach (range(1, $parts) as $part) {
        $rfq->refresh()->completeSourcingPart($part);
        $rfq->refresh()->completeDataEntryPart($part, userWithRole('Data Entry'));
        $rfq->refresh()->finalizePart($part);
        $rfq->refresh()->approveSeniorOpsPart($part, userWithRole('HBDs Operations'));
        $rfq->refresh()->approveHeadOfBdPart($part, userWithRole('Head of Business Development'));
        $rfq->refresh()->recordGmAssistantPart($part, $submitter);
    }

    return $rfq->refresh();
}

/**
 * The General Manager ($gm) rejects $rfq — or its $part — on its page's popup.
 */
function gmRejects(User $gm, Rfq $rfq, string $reason, ?int $part = null, string $to = 'gm_assistant', bool $asReturn = false): void
{
    test()->actingAs($gm)
        ->patch(route('admin.rfqs.reject-gm', $rfq->refresh()), ['part' => $part, 'target_stage' => $to, 'reason' => $reason, 'as_return' => $asReturn ? '1' : ''])
        ->assertSessionHasNoErrors()->assertRedirect();
}

/**
 * The report's lines as $viewer sees them: the RFQ, who submitted it and why
 * it was rejected.
 *
 * @param  array<string, mixed>  $query
 * @return array<int, array{0: string, 1: string, 2: ?string}>
 */
function rejectionLines(User $viewer, array $query = []): array
{
    return test()->actingAs($viewer)->get(route('admin.reports.gm-rejections', $query))->assertOk()->viewData('report')['rows']
        ->map(fn (array $row) => [$row['label'], $row['submitters']->pluck('name')->join(', '), $row['reason']])
        ->all();
}

it('is for the General Manager, Admin and HR Executive only, in their sidebars', function () {
    $url = route('admin.reports.gm-rejections');

    foreach (['Admin', 'General Manager', 'HR Executive'] as $role) {
        test()->actingAs(userWithRole($role))->get($url)->assertOk();
        test()->actingAs(userWithRole($role))->get(route('admin.dashboard'))->assertOk()->assertSee('href="'.$url.'"', false);
    }

    foreach (['GMs Operations', 'HBDs Operations', 'Operation Assistant Trainee', 'Head of Business Development', 'Business Development', 'Sourcing', 'Data Entry'] as $role) {
        test()->actingAs(userWithRole($role))->get($url)->assertForbidden();
        test()->actingAs(userWithRole($role))->get(route('admin.dashboard'))->assertOk()->assertDontSee($url);
    }

    // The other reports stay closed to the General Manager, and off their tabs.
    test()->actingAs(userWithRole('General Manager'))->get(route('admin.reports.marketing'))->assertForbidden();
    test()->actingAs(userWithRole('General Manager'))->get($url)->assertDontSee(route('admin.reports.marketing'));
    test()->actingAs(userWithRole('HBDs Operations'))->get(route('admin.reports.marketing'))->assertOk()->assertDontSee($url);
});

it('shows HR Executive every rejection, without links to the RFQs they can\'t open', function () {
    $hr = User::factory()->create()->assignRole('HR Executive');
    $rfq = submittedToGm('RFQ1858', namedHolder('GMs Operations', 'Sam Rivera'));
    gmRejects(userWithRole('General Manager'), $rfq, 'No file found');

    expect($hr->can('rfqs.view'))->toBeFalse()
        ->and(rejectionLines($hr))->toBe([['RFQ1858', 'Sam Rivera', 'No file found']]);
    test()->actingAs($hr)->get(route('admin.reports.gm-rejections'))->assertDontSee(route('admin.rfqs.show', $rfq));
});

it('lists what the General Manager rejected to GMs Operations, latest first, with who submitted it and why', function () {
    $gm = namedHolder('General Manager', 'Morgan Ito');
    $sam = namedHolder('GMs Operations', 'Sam Rivera');
    $riley = namedHolder('GMs Operations', 'Riley Chen');
    $split = submittedToGm('RFQ1808', $sam, parts: 2);
    $whole = submittedToGm('RFQ1858', $riley);

    // Two parts of one RFQ, moments apart (part 1 submitted again in
    // between — until it is, the rest of the RFQ is held): each with its own reason.
    gmRejects($gm, $split, 'No file found', part: 1);
    $split->refresh()->recordGmAssistantPart(1, $sam);
    gmRejects($gm, $split, 'Wrong totals', part: 2);
    rejectionClock('2026-12-08 10:00');
    gmRejects($gm, $whole, 'Payment terms missing');

    expect(rejectionLines($gm))->toBe([
        ['RFQ1858', 'Riley Chen', 'Payment terms missing'],
        ['RFQ1808-P2 of P2', 'Sam Rivera', 'Wrong totals'],
        ['RFQ1808-P1 of P2', 'Sam Rivera', 'No file found'],
    ])
        ->and(rejectionLines(userWithRole('Admin'), ['people' => [$riley->id]]))->toBe([['RFQ1858', 'Riley Chen', 'Payment terms missing']]);

    test()->actingAs($gm)->get(route('admin.reports.gm-rejections'))
        ->assertSee('3 rejections of 2 RFQs')
        ->assertSeeInOrder(['Sam Rivera: 2', 'Riley Chen: 1'])
        ->assertSeeInOrder(['RFQ number', 'Customer code', 'Rejection comment'])
        ->assertSeeInOrder(['RFQ1858', 'Chinaware', 'WC0305', 'Payment terms missing', 'Dec 08, 2026 10:00 AM', 'Riley Chen', 'Morgan Ito', 'Still with GMs Operations']);
});

it('gives the RFQs rejected as a percentage of those completed in the same dates', function () {
    $gm = userWithRole('General Manager');
    $sam = userWithRole('GMs Operations');
    $riley = userWithRole('GMs Operations');
    $close = function (string $number, User $submitter) use ($gm): void {
        $rfq = submittedToGm($number, $submitter);
        $rfq->approveByGm($gm);
        $rfq->refresh()->closeOut(userWithRole('Business Development'));
    };
    $figures = fn (array $query = []) => collect(test()->actingAs($gm)->get(route('admin.reports.gm-rejections', $query))->assertOk()->viewData('report'))
        ->only(['rejections', 'rfqs', 'completed', 'rate'])->all();

    // Last month's close counts in last month.
    rejectionClock('2026-11-30 23:50');
    $close('RFQ1', $sam);
    rejectionClock('2026-12-08 09:00');

    // Rejected, with none completed yet: no percentage to give.
    $rejected = submittedToGm('RFQ2', $sam);
    gmRejects($gm, $rejected, 'No file found');
    expect($figures())->toBe(['rejections' => 1, 'rfqs' => 1, 'completed' => 0, 'rate' => null]);
    test()->actingAs($gm)->get(route('admin.reports.gm-rejections'))->assertSee('No RFQs completed in these dates');

    // Rejected twice, it's still one RFQ.
    $rejected->refresh()->recordGmAssistantPart(1, $sam);
    gmRejects($gm, $rejected, 'Still none');
    $close('RFQ3', $sam);
    $close('RFQ4', $riley);
    $close('RFQ5', $riley);

    expect($figures())->toBe(['rejections' => 2, 'rfqs' => 1, 'completed' => 3, 'rate' => 33.33])
        // Someone's own: what they submitted, rejected and completed.
        ->and($figures(['people' => [$sam->id]]))->toBe(['rejections' => 2, 'rfqs' => 1, 'completed' => 1, 'rate' => 100.0])
        ->and($figures(['people' => [$riley->id]]))->toBe(['rejections' => 0, 'rfqs' => 0, 'completed' => 2, 'rate' => 0.0])
        ->and($figures(['from' => '2026-11-01', 'to' => '2026-11-30']))->toBe(['rejections' => 0, 'rfqs' => 0, 'completed' => 1, 'rate' => 0.0]);

    test()->actingAs($gm)->get(route('admin.reports.gm-rejections'))
        ->assertSeeInOrder(['Total rejected RFQs', 'Rejected 2 times in all', 'Completed RFQs', 'RFQ rejection percentage', '33.33%', '1 ÷ 3 × 100']);
});

it('counts a whole split sent back together as one rejection, and one rejected again as another', function () {
    $gm = userWithRole('General Manager');
    $sam = namedHolder('GMs Operations', 'Sam Rivera');
    $rfq = submittedToGm('RFQ1808', $sam, parts: 2);

    gmRejects($gm, $rfq, 'Start again');
    expect(rejectionLines($gm))->toBe([['RFQ1808', 'Sam Rivera', 'Start again']]);

    rejectionClock('2026-12-08 11:00');
    foreach ([1, 2] as $part) {
        $rfq->refresh()->recordGmAssistantPart($part, $sam);
    }
    test()->actingAs($gm)->get(route('admin.reports.gm-rejections'))->assertSee('Back with General Manager');
    gmRejects($gm, $rfq, 'Still wrong', part: 1);

    expect(rejectionLines($gm))->toBe([['RFQ1808-P1 of P2', 'Sam Rivera', 'Still wrong'], ['RFQ1808', 'Sam Rivera', 'Start again']]);
});

it('leaves out Returns for changes, and what went back to anyone else', function () {
    $gm = userWithRole('General Manager');
    $sam = userWithRole('GMs Operations');

    gmRejects($gm, submittedToGm('RFQ1', $sam), 'Small change', asReturn: true);
    gmRejects($gm, submittedToGm('RFQ2', $sam), 'Wrong supplier', to: 'sourcing');
    gmRejects($gm, submittedToGm('RFQ3', $sam), 'Margin', to: 'head_of_bd_review');

    expect(rejectionLines($gm))->toBe([]);
    test()->actingAs($gm)->get(route('admin.reports.gm-rejections'))->assertSee('No RFQs were rejected to GMs Operations in these dates.');
});

it('covers this month by default and any dates asked for, by the day in Colombo', function () {
    $gm = userWithRole('General Manager');
    $sam = namedHolder('GMs Operations', 'Sam Rivera');

    rejectionClock('2026-03-10 09:00');
    gmRejects($gm, submittedToGm('RFQ1', $sam), 'In March');
    rejectionClock('2026-11-30 23:50');
    gmRejects($gm, submittedToGm('RFQ2', $sam), 'Late in November');
    rejectionClock('2026-12-01 00:10');
    gmRejects($gm, submittedToGm('RFQ3', $sam), 'Early in December');
    rejectionClock('2026-12-08 09:00');

    expect(array_column(rejectionLines($gm), 0))->toBe(['RFQ3'])
        ->and(array_column(rejectionLines($gm, ['from' => '2026-11-30', 'to' => '2026-11-30']), 0))->toBe(['RFQ2'])
        ->and(array_column(rejectionLines($gm, ['from' => '2026-01-01', 'to' => '2026-12-08']), 0))->toBe(['RFQ3', 'RFQ2', 'RFQ1']);
});

it('keeps the line when its reason\'s comment is deleted, and uses the roles\' names now', function () {
    $gm = userWithRole('General Manager');
    gmRejects($gm, submittedToGm('RFQ1858', namedHolder('GMs Operations', 'Sam Rivera')), 'No file found');
    RfqComment::query()->where('action', 'rejected')->delete();
    Role::findBySlug('GMs Operations')->update(['name' => 'Assistant General Manager']);

    expect(rejectionLines($gm))->toBe([['RFQ1858', 'Sam Rivera', null]]);
    test()->actingAs($gm)->get(route('admin.reports.gm-rejections'))->assertSee('Still with Assistant General Manager');
});

it('gives the report to the General Manager, Admin and HR Executive roles there already, and nobody else', function () {
    $first = require database_path('migrations/2026_12_08_025943_add_gm_rejections_report_permission.php');
    $hr = require database_path('migrations/2026_12_08_033051_give_hr_executive_gm_rejections_report.php');
    $first->down();
    expect(userWithRole('Admin')->canViewGmRejections())->toBeFalse();

    // Run twice, nothing's given twice.
    foreach ([$first, $hr, $first, $hr] as $migration) {
        $migration->up();
    }

    expect(Role::query()->whereHas('permissions', fn ($permissions) => $permissions->where('name', 'reports.gm-rejections'))->pluck('slug')->sort()->values()->all())
        ->toBe(['admin', 'general-manager', 'hr-executive']);
});

it('marks the Returns made before they were recorded as such, however the database writes their meta', function (string $meta) {
    $gm = userWithRole('General Manager');
    $sam = userWithRole('GMs Operations');
    $rfq = submittedToGm('RFQ1858', $sam, parts: 2);
    gmRejects($gm, $rfq, 'Small change', part: 1, asReturn: true);
    $rfq->refresh()->recordGmAssistantPart(1, $sam);
    gmRejects($gm, $rfq, 'No file found', part: 2);
    DB::table('rfq_returns')->update(['is_return' => false]);
    DB::table('rfq_comments')->where('body', 'Small change')->update(['meta' => $meta]);

    (require database_path('migrations/2026_12_08_025942_mark_returns_missed_on_rfq_returns.php'))->up();

    expect(RfqReturn::query()->pluck('is_return', 'part_number')->all())->toBe([1 => true, 2 => false]);
})->with([
    'MySQL' => '{"part": 1, "stage": "GMs Operations", "returned": true}',
    'SQLite' => '{"stage":"GMs Operations","part":1,"returned":true}',
]);
