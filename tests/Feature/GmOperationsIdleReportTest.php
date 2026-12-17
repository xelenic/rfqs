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
