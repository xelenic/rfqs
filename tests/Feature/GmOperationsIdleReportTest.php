<?php

use App\Models\Attendance;
use App\Models\AttendanceSheet;
use App\Models\Rfq;
use App\Models\RfqStep;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\GmAssistantIdle;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    foreach ([...Rfq::WORKFLOW_ROLES, 'Admin', 'HR Executive'] as $role) {
        Role::findOrCreate($role);
    }

    // 2026-12-14 is a Monday: 08:30–17:00, lunch 12:30–13:30 — 7h 30m.
    test()->travelTo(idleAt('2026-12-16 09:00'));
});

/**
 * A moment in Colombo.
 */
function idleAt(string $at): CarbonImmutable
{
    return CarbonImmutable::parse($at, Setting::DEFAULT_TIMEZONE);
}

/**
 * $person's stretch on a part at GMs Operations' step, from $from to $to,
 * submitted at its end if $submitted.
 */
function gmOperationsStretch(User $person, string $from, string $to, bool $submitted = true, string $number = 'RFQ1900'): RfqStep
{
    return RfqStep::factory()->create([
        'rfq_id' => Rfq::factory()->create(['rfq_number' => $number]),
        'step' => 'gm_assistant',
        'worked_by' => $person->id,
        'started_at' => idleAt($from),
        'ended_at' => idleAt($to),
        'ended_by_role' => $submitted,
    ]);
}

/**
 * The report as $viewer sees it.
 *
 * @param  array<string, mixed>  $query
 * @return array<string, mixed>
 */
function idleReport(User $viewer, array $query = []): array
{
    return test()->actingAs($viewer)->get(route('admin.reports.gm-operations-idle', $query))->assertOk()->viewData('report');
}

it('is for Admin, the General Manager and HR Executive only', function () {
    foreach (['Admin', 'General Manager', 'HR Executive'] as $role) {
        test()->actingAs(userWithRole($role))->get(route('admin.reports.gm-operations-idle'))->assertOk()->assertSee('Idle Time');
    }

    foreach (['GMs Operations', 'Sourcing', 'HBDs Operations'] as $role) {
        test()->actingAs(userWithRole($role))->get(route('admin.reports.gm-operations-idle'))->assertForbidden();
    }
});

it('splits a day\'s working time into active and idle, with its stretches in order', function () {
    $sachini = userWithRole('GMs Operations');
    gmOperationsStretch($sachini, '2026-12-14 09:00', '2026-12-14 10:00', number: 'RFQ1901');
    gmOperationsStretch($sachini, '2026-12-14 11:00', '2026-12-14 12:00', submitted: false, number: 'RFQ1902');

    $report = idleReport(userWithRole('General Manager'), ['from' => '2026-12-14', 'to' => '2026-12-14']);
    $day = $report['rows']->sole();

    // Idle: 08:30–09:00, 10:00–11:00, and 12:00–17:00 less lunch (4h) — the longest.
    expect([$day['working'], $day['active'], $day['idle'], $day['rate'], $day['longest'], $day['submitted']])
        ->toBe([27000, 7200, 19800, 73.33, 14400, 1])
        ->and($report['timelines']->sole()['entries']->map(fn (array $entry) => [$entry['kind'], $entry['from']->format('H:i'), $entry['seconds']])->all())
        ->toBe([['idle', '08:30', 1800], ['active', '09:00', 3600], ['idle', '10:00', 3600], ['active', '11:00', 3600], ['idle', '12:00', 14400]]);
});

it('adds the days up by week or month, skipping days off and holidays', function () {
    $sachini = userWithRole('GMs Operations');
    Setting::putHolidays(['2026-12-15' => 'Poya']);
    gmOperationsStretch($sachini, '2026-12-14 09:00', '2026-12-14 10:00');
    gmOperationsStretch($sachini, '2026-12-16 08:30', '2026-12-16 08:45');

    $byDay = idleReport(userWithRole('Admin'), ['from' => '2026-12-12', 'to' => '2026-12-16']);
    $byWeek = idleReport(userWithRole('Admin'), ['from' => '2026-12-12', 'to' => '2026-12-16', 'by' => 'week']);

    // Saturday counts by the company's week; Sunday and the holiday don't. Today counts up to 09:00.
    expect($byDay['rows']->pluck('from')->all())->not->toContain('2026-12-13', '2026-12-15')
        ->and($byDay['rows']->last()['working'])->toBe(1800)
        ->and($byWeek['rows']->map(fn (array $row) => [$row['from'], $row['to']])->all())->toBe([['2026-12-12', '2026-12-12'], ['2026-12-14', '2026-12-16']])
        ->and($byWeek['total'])->toMatchArray(['working' => $byDay['total']['working'], 'active' => 4500, 'submitted' => 2]);
})->skip(fn () => ! (Setting::weekOn('2026-12-12')['saturday']['working'] ?? false), 'The company week has no Saturday.');

it('counts no working time on a day of leave, and only the half worked on a half day', function () {
    $sachini = userWithRole('GMs Operations');
    Setting::put('attendance_since', '2026-12-01');
    Attendance::factory()->absent()->for(AttendanceSheet::factory()->state(['date' => '2026-12-14', 'approved_at' => now()]), 'sheet')->create(['user_id' => $sachini->id]);
    Attendance::factory()->for(AttendanceSheet::factory()->state(['date' => '2026-12-15', 'approved_at' => now()]), 'sheet')
        ->create(['user_id' => $sachini->id, 'status' => Attendance::HALF_DAY, 'half_off' => 'morning']);

    $rows = idleReport(userWithRole('HR Executive'), ['from' => '2026-12-14', 'to' => '2026-12-15'])['rows']->keyBy('from');

    // Off the morning (08:30–12:30): 13:30–17:00 is left.
    expect([$rows['2026-12-14']['working'], $rows['2026-12-14']['leave_days']])->toBe([0, 1])
        ->and($rows['2026-12-15']['working'])->toBe(12600);
});

it('counts each idle alert once, however many people it went to', function () {
    $sachini = userWithRole('GMs Operations');
    test()->travelTo(idleAt('2026-12-14 10:00'));
    Notification::send([userWithRole('HBDs Operations'), userWithRole('Admin')], new GmAssistantIdle($sachini, 10, 2));
    test()->travelTo(idleAt('2026-12-16 09:00'));

    expect(idleReport(userWithRole('Admin'), ['from' => '2026-12-14', 'to' => '2026-12-14'])['total']['alerts'])->toBe(1);
});

it('counts the idle time when a part was waiting and nobody had started it', function () {
    $sachini = userWithRole('GMs Operations');
    $sourcing = userWithRole('Sourcing');

    // Reached GMs Operations at 10:30, first started at 14:00 (by anyone).
    $waited = Rfq::factory()->create(['rfq_number' => 'RFQ1910', 'status' => 'Pending']);
    $waited->assignees()->attach($sourcing->id, ['part_number' => 1, 'head_of_bd_approved_at' => idleAt('2026-12-14 10:30'), 'gm_assistant_started_at' => idleAt('2026-12-14 14:00')]);
    RfqStep::factory()->create(['rfq_id' => $waited->id, 'part_number' => 1, 'step' => 'gm_assistant', 'worked_by' => $sachini->id,
        'started_at' => idleAt('2026-12-14 14:00'), 'ended_at' => idleAt('2026-12-14 15:00'), 'ended_by_role' => true]);
    gmOperationsStretch($sachini, '2026-12-14 09:00', '2026-12-14 11:00', number: 'RFQ1911');

    $report = idleReport(userWithRole('General Manager'), ['from' => '2026-12-14', 'to' => '2026-12-14']);
    $day = $report['rows']->sole();

    // Waiting 10:30–14:00; busy until 11:00, lunch 12:30–13:30: 11:00–12:30 and 13:30–14:00 is 2h.
    expect([$day['idle'], $day['idle_waiting']])->toBe([27000 - 10800, 7200])
        ->and($report['total']['waiting_rate'])->toBe(26.67)
        ->and($report['timelines']->sole()['entries']->where('kind', 'idle')->map(fn (array $entry) => [$entry['from']->format('H:i'), $entry['waiting']])->values()->all())
        ->toBe([['08:30', 0], ['11:00', 7200], ['15:00', 0]]);
});

it('counts no waiting time for a part still waiting on a stopped RFQ past when it stopped', function () {
    $sachini = userWithRole('GMs Operations');
    $held = Rfq::factory()->create(['status' => 'On Hold', 'status_changed_at' => idleAt('2026-12-14 09:30')]);
    $held->assignees()->attach(userWithRole('Sourcing')->id, ['part_number' => 1, 'head_of_bd_approved_at' => idleAt('2026-12-14 09:00')]);

    expect(idleReport(userWithRole('Admin'), ['from' => '2026-12-14', 'to' => '2026-12-14'])['rows']->sole()['idle_waiting'])->toBe(1800);
});

it('lists the RFQs that waited while they were idle, and which are still waiting', function () {
    $sachini = userWithRole('GMs Operations');
    $sourcing = userWithRole('Sourcing');

    // Waited 10:30–14:00 and was then started; she was busy until 11:00 — 2h idle while it waited.
    $started = Rfq::factory()->create(['rfq_number' => 'RFQ1920', 'status' => 'Pending']);
    $started->assignees()->attach($sourcing->id, ['part_number' => 1, 'head_of_bd_approved_at' => idleAt('2026-12-14 10:30'), 'gm_assistant_started_at' => idleAt('2026-12-14 14:00')]);
    gmOperationsStretch($sachini, '2026-12-14 09:00', '2026-12-14 11:00', number: 'RFQ1921');

    // Reached the step at 16:00 and nobody has started it.
    $waiting = Rfq::factory()->create(['rfq_number' => 'RFQ1922', 'status' => 'Pending']);
    $waiting->assignees()->attach($sourcing->id, ['part_number' => 1, 'head_of_bd_approved_at' => idleAt('2026-12-14 16:00')]);

    $report = idleReport(userWithRole('Admin'), ['from' => '2026-12-14', 'to' => '2026-12-14']);

    expect($report['total']['waited_rfqs'])->toBe(2)
        ->and($report['waited']->map(fn (array $waited) => [$waited['label'], $waited['reached']->format('H:i'), $waited['left']?->format('H:i'), $waited['seconds']])->all())
        ->toBe([['RFQ1920', '10:30', '14:00', 7200], ['RFQ1922', '16:00', null, 3600]])
        ->and($report['timelines']->sole()['entries']->where('kind', 'idle')->map(fn (array $entry) => $entry['parts']->pluck('label')->all())->values()->all())
        ->toBe([[], ['RFQ1920'], ['RFQ1922']]);

    test()->actingAs(userWithRole('Admin'))->get(route('admin.reports.gm-operations-idle', ['from' => '2026-12-14', 'to' => '2026-12-14']))
        ->assertSee('RFQs waiting while idle')->assertSee('RFQ1922')->assertSee('Still waiting');
});

/**
 * The "how it's worked out" popup for $person's idle time from $from to $to, as $viewer sees it.
 *
 * @param  array<string, mixed>  $query
 */
function idleBreakdown(User $viewer, User $person, string $from, string $to, array $query = []): TestResponse
{
    return test()->actingAs($viewer)->get(route('admin.reports.gm-operations-idle.breakdown', ['user' => $person->id, 'from' => $from, 'to' => $to] + $query));
}

it('opens how each row\'s idle time is worked out from the report', function () {
    $sachini = userWithRole('GMs Operations');
    gmOperationsStretch($sachini, '2026-12-14 09:00', '2026-12-14 10:00');

    test()->actingAs(userWithRole('General Manager'))->get(route('admin.reports.gm-operations-idle', ['from' => '2026-12-14', 'to' => '2026-12-14']))
        ->assertOk()
        ->assertSee('id="idleBreakdownModal"', false)
        ->assertSee('data-idle-breakdown="'.e(route('admin.reports.gm-operations-idle.breakdown', ['user' => $sachini->id, 'from' => '2026-12-14', 'to' => '2026-12-14'])).'"', false);
});

it('shows a day\'s idle time as working time less active time, with its hours and stretches', function () {
    $sachini = userWithRole('GMs Operations');
    gmOperationsStretch($sachini, '2026-12-14 09:00', '2026-12-14 10:00', number: 'RFQ1931');
    gmOperationsStretch($sachini, '2026-12-14 14:00', '2026-12-14 15:00', submitted: false, number: 'RFQ1932');
    $viewer = userWithRole('HR Executive');

    $row = idleReport($viewer, ['from' => '2026-12-14', 'to' => '2026-12-14'])['rows']->sole();
    $response = idleBreakdown($viewer, $sachini, '2026-12-14', '2026-12-14')->assertOk();
    $day = $response->viewData('days')->sole();

    // The same figures as the report's row, and its idle stretches add up to its idle time.
    expect($response->viewData('total'))->toMatchArray(['working' => $row['working'], 'active' => $row['active'], 'idle' => $row['idle']])
        ->and($row['idle'])->toBe($row['working'] - $row['active'])
        ->and((int) $day['entries']->where('kind', 'idle')->sum('seconds'))->toBe($row['idle'])
        ->and((int) collect($day['periods'])->sum('seconds'))->toBe($row['working']);

    $response->assertSee($sachini->name)
        ->assertSee('Working time')
        ->assertSeeText('= Idle time')
        ->assertSeeText('Idle % = ')
        ->assertSee($day['periods'][0]['from']->format('g:i A'))
        ->assertSeeInOrder(['RFQ1931', 'submitted', 'RFQ1932'])
        ->assertSee('Idle with work waiting');
});

it('says why the RFQs\' idle while they waited can add up to more than idle with work waiting', function () {
    $sachini = userWithRole('GMs Operations');
    $sourcing = userWithRole('Sourcing');
    gmOperationsStretch($sachini, '2026-12-14 09:00', '2026-12-14 11:00', number: 'RFQ1940');

    // Two parts waited at the same time, 10:30–14:00.
    foreach (['RFQ1941', 'RFQ1942'] as $number) {
        Rfq::factory()->create(['rfq_number' => $number, 'status' => 'Pending'])->assignees()
            ->attach($sourcing->id, ['part_number' => 1, 'head_of_bd_approved_at' => idleAt('2026-12-14 10:30'), 'gm_assistant_started_at' => idleAt('2026-12-14 14:00')]);
    }

    $response = idleBreakdown(userWithRole('Admin'), $sachini, '2026-12-14', '2026-12-14')->assertOk();
    $waited = $response->viewData('waited');

    expect($waited->pluck('label')->all())->toBe(['RFQ1941', 'RFQ1942'])
        ->and($waited->sum('seconds'))->toBe(2 * $response->viewData('total')['idle_waiting']);

    $response->assertSee('RFQ1941')->assertSee('RFQ1942')
        ->assertSee('because two or more RFQs often waited at the same time');
});

it('adds a week\'s idle time up day by day, each day opening its own with a way back', function () {
    $sachini = userWithRole('GMs Operations');
    gmOperationsStretch($sachini, '2026-12-14 09:00', '2026-12-14 10:00');
    $viewer = userWithRole('Admin');

    $week = idleReport($viewer, ['from' => '2026-12-14', 'to' => '2026-12-16', 'by' => 'week'])['rows']->sole();
    $response = idleBreakdown($viewer, $sachini, $week['from'], $week['to'])->assertOk();

    expect($response->viewData('total'))->toMatchArray(['working' => $week['working'], 'active' => $week['active'], 'idle' => $week['idle']])
        ->and($response->viewData('days')->pluck('date')->all())->toBe(['2026-12-14', '2026-12-15', '2026-12-16']);

    $dayUrl = route('admin.reports.gm-operations-idle.breakdown', ['user' => $sachini->id, 'from' => '2026-12-14', 'to' => '2026-12-14', 'back_from' => '2026-12-14', 'back_to' => '2026-12-16']);
    $response->assertSee('Day by day')->assertSee('data-idle-breakdown="'.e($dayUrl).'"', false);

    idleBreakdown($viewer, $sachini, '2026-12-14', '2026-12-14', ['back_from' => '2026-12-14', 'back_to' => '2026-12-16'])
        ->assertOk()
        ->assertSee('Back to Dec 14 – Dec 16, 2026');
});

it('opens only for those who see the report, about someone in GMs Operations, for up to a year', function () {
    $sachini = userWithRole('GMs Operations');
    $admin = userWithRole('Admin');

    idleBreakdown(userWithRole('Sourcing'), $sachini, '2026-12-14', '2026-12-14')->assertForbidden();
    idleBreakdown($sachini, $sachini, '2026-12-14', '2026-12-14')->assertForbidden();
    idleBreakdown($admin, userWithRole('Sourcing'), '2026-12-14', '2026-12-14')->assertNotFound();
    idleBreakdown($admin, $sachini, '2026-12-14', '2026-12-12')->assertNotFound();
    idleBreakdown($admin, $sachini, '2026-12-31', '2026-12-31')->assertNotFound();
    idleBreakdown($admin, $sachini, 'yesterday', '2026-12-14')->assertNotFound();
    idleBreakdown($admin, $sachini, '2026-02-30', '2026-03-01')->assertNotFound();
    idleBreakdown($admin, $sachini, '2025-11-01', '2026-12-14')->assertNotFound();
    idleBreakdown($admin, $sachini, '2025-12-17', '2026-12-16')->assertOk();
});

it('shows a day\'s idle with work waiting as the time RFQs waited less the time a part was started', function () {
    $sachini = userWithRole('GMs Operations');
    gmOperationsStretch($sachini, '2026-12-14 09:00', '2026-12-14 11:00', number: 'RFQ1950');
    Rfq::factory()->create(['rfq_number' => 'RFQ1951', 'status' => 'Pending'])->assignees()
        ->attach(userWithRole('Sourcing')->id, ['part_number' => 1, 'head_of_bd_approved_at' => idleAt('2026-12-14 10:30'), 'gm_assistant_started_at' => idleAt('2026-12-14 14:00')]);
    $viewer = userWithRole('General Manager');

    $row = idleReport($viewer, ['from' => '2026-12-14', 'to' => '2026-12-14'])['rows']->sole();
    $response = idleBreakdown($viewer, $sachini, '2026-12-14', '2026-12-14', ['show' => 'waiting'])->assertOk();
    $day = $response->viewData('days')->sole();
    $window = $day['waiting_windows']->sole();

    // It waited while she was on RFQ1950 for a while: that part isn't idle.
    expect($response->viewData('total')['idle_waiting'])->toBe($row['idle_waiting'])
        ->and($window['idle'])->toBe($row['idle_waiting'])
        ->and($window['busy'])->toBeGreaterThan(0)
        ->and($day['waiting_working'] - $window['busy'])->toBe($row['idle_waiting'])
        ->and($window['parts']->pluck('label')->all())->toBe(['RFQ1951'])
        ->and($window['worked_on']->pluck('label')->all())->toBe(['RFQ1950']);

    $response->assertSee('data-breakdown-title="How idle with work waiting is worked out"', false)
        ->assertSeeText('RFQs waiting, in working hours')
        ->assertSeeText('= Idle with work waiting')
        ->assertSeeText('When RFQs were waiting')
        ->assertSee('RFQ1951')
        ->assertSee('data-idle-breakdown="'.e(route('admin.reports.gm-operations-idle.breakdown', ['user' => $sachini->id, 'from' => '2026-12-14', 'to' => '2026-12-14'])).'"', false);

    // The idle time's popup links here, and the report opens it from the row.
    idleBreakdown($viewer, $sachini, '2026-12-14', '2026-12-14')
        ->assertSee('data-idle-breakdown="'.e(route('admin.reports.gm-operations-idle.breakdown', ['user' => $sachini->id, 'from' => '2026-12-14', 'to' => '2026-12-14', 'show' => 'waiting'])).'"', false);
    test()->actingAs($viewer)->get(route('admin.reports.gm-operations-idle', ['from' => '2026-12-14', 'to' => '2026-12-14']))
        ->assertSee('data-idle-breakdown="'.e(route('admin.reports.gm-operations-idle.breakdown', ['user' => $sachini->id, 'from' => '2026-12-14', 'to' => '2026-12-14', 'show' => 'waiting'])).'"', false);
});

it('adds a week\'s idle with work waiting up day by day, each day opening its own', function () {
    $sachini = userWithRole('GMs Operations');
    Rfq::factory()->create(['rfq_number' => 'RFQ1960', 'status' => 'Pending'])->assignees()
        ->attach(userWithRole('Sourcing')->id, ['part_number' => 1, 'head_of_bd_approved_at' => idleAt('2026-12-14 10:30')]);
    $viewer = userWithRole('Admin');

    $week = idleReport($viewer, ['from' => '2026-12-14', 'to' => '2026-12-16', 'by' => 'week'])['rows']->sole();
    $response = idleBreakdown($viewer, $sachini, $week['from'], $week['to'], ['show' => 'waiting'])->assertOk();

    expect($response->viewData('total')['idle_waiting'])->toBe($week['idle_waiting'])
        ->and($response->viewData('days')->sum('idle_waiting'))->toBe($week['idle_waiting']);

    $dayUrl = route('admin.reports.gm-operations-idle.breakdown', ['user' => $sachini->id, 'from' => '2026-12-15', 'to' => '2026-12-15', 'back_from' => '2026-12-14', 'back_to' => '2026-12-16', 'show' => 'waiting']);
    $response->assertSee('Day by day')->assertSee('data-idle-breakdown="'.e($dayUrl).'"', false);

    idleBreakdown($viewer, $sachini, '2026-12-15', '2026-12-15', ['back_from' => '2026-12-14', 'back_to' => '2026-12-16', 'show' => 'waiting'])
        ->assertOk()
        ->assertSee('data-idle-breakdown="'.e(route('admin.reports.gm-operations-idle.breakdown', ['user' => $sachini->id, 'from' => '2026-12-14', 'to' => '2026-12-16', 'show' => 'waiting'])).'"', false)
        ->assertSee('RFQ1960')
        ->assertSee('Still waiting');
});

it('shows how an RFQ\'s idle while it waited is worked out, piece by piece', function () {
    $sachini = userWithRole('GMs Operations');
    gmOperationsStretch($sachini, '2026-12-14 09:00', '2026-12-14 11:00', number: 'RFQ1970');
    $waited = Rfq::factory()->create(['rfq_number' => 'RFQ1971', 'status' => 'Pending']);
    $waited->assignees()->attach(userWithRole('Sourcing')->id, ['part_number' => 1, 'head_of_bd_approved_at' => idleAt('2026-12-14 10:30')]);
    RfqStep::factory()->create(['rfq_id' => $waited->id, 'part_number' => 1, 'step' => 'gm_assistant', 'worked_by' => $sachini->id,
        'started_at' => idleAt('2026-12-14 14:00'), 'ended_at' => idleAt('2026-12-14 15:00'), 'ended_by_role' => true]);
    $viewer = userWithRole('HR Executive');

    $line = idleReport($viewer, ['from' => '2026-12-14', 'to' => '2026-12-14'])['waited']->firstWhere('label', 'RFQ1971');
    $url = route('admin.reports.gm-operations-idle.breakdown', ['user' => $sachini->id, 'from' => '2026-12-14', 'to' => '2026-12-14', 'show' => 'rfq', 'rfq' => $waited->id, 'part' => 1]);
    $response = test()->actingAs($viewer)->get($url)->assertOk();
    $wait = $response->viewData('wait');

    // It waited partly while she was on RFQ1970 (not idle), and partly outside her working hours (not counted).
    expect($wait['idle'])->toBe($line['seconds'])
        ->and($wait['waiting'] - $wait['busy'])->toBe($wait['idle'])
        ->and($wait['segments']->pluck('kind')->unique()->sort()->values()->all())->toBe(['busy', 'idle', 'off'])
        ->and($wait['segments']->firstWhere('kind', 'busy')['worked_on']->pluck('label')->all())->toBe(['RFQ1970'])
        ->and([$wait['reached_because'], $wait['left_because'], $wait['started_by']?->id])->toBe(['approved', 'started', $sachini->id]);

    $response->assertSee('data-breakdown-title="How idle while it waited is worked out"', false)
        ->assertSeeText('= Idle while it waited')
        ->assertSee('approved by the Head of Business Development')
        ->assertSee('started by '.$sachini->name)
        ->assertSee('Outside working hours');

    // The report's line opens it, and so does the day's popup.
    test()->actingAs($viewer)->get(route('admin.reports.gm-operations-idle', ['from' => '2026-12-14', 'to' => '2026-12-14']))
        ->assertSee('data-idle-breakdown="'.e($url).'"', false);
    idleBreakdown($viewer, $sachini, '2026-12-14', '2026-12-14')->assertSee('data-idle-breakdown="'.e($url).'"', false);
});

it('shows the part of an RFQ\'s wait outside the report\'s dates as not counted, over dates of any length', function () {
    $sachini = userWithRole('GMs Operations');
    $waiting = Rfq::factory()->create(['rfq_number' => 'RFQ1980', 'status' => 'Pending']);
    $waiting->assignees()->attach(userWithRole('Sourcing')->id, ['part_number' => 1, 'head_of_bd_approved_at' => idleAt('2026-12-14 10:30')]);
    $admin = userWithRole('Admin');

    $response = idleBreakdown($admin, $sachini, '2026-12-15', '2026-12-15', ['show' => 'rfq', 'rfq' => $waiting->id, 'part' => 1])->assertOk();
    $segments = $response->viewData('wait')['segments'];

    expect([$segments->first()['kind'], $segments->last()['kind']])->toBe(['outside', 'outside'])
        ->and($response->viewData('wait')['idle'])->toBe(idleReport($admin, ['from' => '2026-12-15', 'to' => '2026-12-15'])['waited']->sole()['seconds']);

    $response->assertSee('Still waiting')->assertSeeText('Outside the report\'s dates');

    idleBreakdown($admin, $sachini, '2026-10-01', '2026-12-16', ['show' => 'rfq', 'rfq' => $waiting->id, 'part' => 1])->assertOk();
    idleBreakdown($admin, $sachini, '2026-12-15', '2026-12-15', ['show' => 'rfq', 'rfq' => $waiting->id, 'part' => 2])->assertNotFound();
    idleBreakdown($admin, $sachini, '2026-12-15', '2026-12-15', ['show' => 'rfq', 'rfq' => 'x', 'part' => 1])->assertNotFound();
    idleBreakdown(userWithRole('Sourcing'), $sachini, '2026-12-15', '2026-12-15', ['show' => 'rfq', 'rfq' => $waiting->id, 'part' => 1])->assertForbidden();
});

it('opens the summary cards\' idle time and idle with work waiting, person by person when there are several', function () {
    $sachini = userWithRole('GMs Operations');
    $kasun = userWithRole('GMs Operations');
    gmOperationsStretch($sachini, '2026-12-14 09:00', '2026-12-14 10:00');
    gmOperationsStretch($kasun, '2026-12-14 11:00', '2026-12-14 12:30', number: 'RFQ1990');
    $viewer = userWithRole('General Manager');
    $range = ['from' => '2026-12-14', 'to' => '2026-12-15'];

    $report = idleReport($viewer, $range);
    $ids = $report['people']->map(fn (array $person) => $person['user']->id)->values()->all();
    $everyoneUrl = route('admin.reports.gm-operations-idle.breakdown', ['people' => $ids] + $range);

    test()->actingAs($viewer)->get(route('admin.reports.gm-operations-idle', $range))
        ->assertSee('data-idle-breakdown="'.e($everyoneUrl).'"', false)
        ->assertSee('data-idle-breakdown="'.e(route('admin.reports.gm-operations-idle.breakdown', ['people' => $ids] + $range + ['show' => 'waiting'])).'"', false);

    $response = test()->actingAs($viewer)->get($everyoneUrl)->assertOk();

    expect($response->viewData('total'))->toMatchArray(['working' => $report['total']['working'], 'active' => $report['total']['active'], 'idle' => $report['total']['idle']])
        ->and($response->viewData('rows')->map(fn (array $row) => [$row['user']->id, $row['idle']])->all())
        ->toBe($report['people']->map(fn (array $person) => [$person['user']->id, $person['idle']])->all());

    $sachinisUrl = route('admin.reports.gm-operations-idle.breakdown', ['user' => $sachini->id] + $range + ['back_people' => $ids]);
    $response->assertSeeText('Person by person')->assertSee($kasun->name)
        ->assertSee('data-idle-breakdown="'.e($sachinisUrl).'"', false);

    test()->actingAs($viewer)->get($sachinisUrl)->assertOk()
        ->assertSee('Back to everyone')
        ->assertSee('data-idle-breakdown="'.e($everyoneUrl).'"', false);

    test()->actingAs($viewer)->get(route('admin.reports.gm-operations-idle.breakdown', ['people' => $ids] + $range + ['show' => 'waiting']))
        ->assertOk()
        ->assertSee('data-breakdown-title="How idle with work waiting is worked out"', false)
        ->assertSeeText('= Idle with work waiting');

    // With one person picked, the card opens theirs.
    test()->actingAs($viewer)->get(route('admin.reports.gm-operations-idle', $range + ['people' => [$kasun->id]]))
        ->assertSee('data-idle-breakdown="'.e(route('admin.reports.gm-operations-idle.breakdown', ['user' => $kasun->id] + $range)).'"', false);
});
