<?php

use App\DayTimeline;
use App\Models\Rfq;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Spatie\Permission\Models\Permission;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    foreach ([...Rfq::WORKFLOW_ROLES, 'Admin', 'HR Executive'] as $role) {
        Role::findOrCreate($role);
    }

    foreach (['Admin', 'HR Executive'] as $role) {
        Role::findOrCreate($role)->givePermissionTo(Permission::findOrCreate('users.view'));
    }
});

/**
 * Travels to $at ("Y-m-d H:i") in Colombo: 08:30–17:00 on weekdays, lunch
 * 12:30–13:30.
 */
function dayClock(string $at): void
{
    test()->travelTo(CarbonImmutable::parse($at, Setting::DEFAULT_TIMEZONE));
}

/**
 * RFQ $number, waiting for Data Entry to start on it.
 */
function timelinePartForDataEntry(string $number, string $subject = 'Chinaware'): Rfq
{
    $rfq = splitAmong(Rfq::factory()->create(['rfq_number' => $number, 'subject' => $subject, 'created_by' => null]), [1 => userWithRole('Sourcing')]);
    $rfq->refresh()->completeSourcingPart(1);

    return $rfq->refresh();
}

/**
 * Morgan Ito's Wednesday 16 December in Data Entry: RFQ2001 from 9:00,
 * paused at 9:40 for a price, resumed 10:30 and sent to finalize at 11:15;
 * then RFQ2002 from 11:20, sent at 12:00.
 */
function dataEntryDay(): User
{
    $morgan = tap(userWithRole('Data Entry'))->update(['name' => 'Morgan Ito']);
    dayClock('2026-12-16 08:30');
    [$first, $second] = [timelinePartForDataEntry('RFQ2001'), timelinePartForDataEntry('RFQ2002', 'Pocket garden')];

    dayClock('2026-12-16 09:00');
    $first->startDataEntryPart(1, $morgan);
    dayClock('2026-12-16 09:40');
    $first->refresh()->pauseDataEntryPart(1, $morgan, 'Waiting for a price');
    dayClock('2026-12-16 10:30');
    $first->refresh()->resumeDataEntryPart(1, $morgan);
    dayClock('2026-12-16 11:15');
    $first->refresh()->completeDataEntryPart(1, $morgan);
    dayClock('2026-12-16 11:20');
    $second->startDataEntryPart(1, $morgan);
    dayClock('2026-12-16 12:00');
    $second->refresh()->completeDataEntryPart(1, $morgan);
    dayClock('2026-12-18 10:00');

    return $morgan;
}

/**
 * A day's entries: [from, to, RFQ, what ended it or what it was].
 *
 * @return array<int, array{0: string, 1: ?string, 2: string, 3: string}>
 */
function dayEntries(User $user, string $day): array
{
    return DayTimeline::for($user, $day)['entries']
        ->map(fn (array $entry) => [$entry['from']->format('H:i'), isset($entry['to']) ? $entry['to']->format('H:i') : null, $entry['name'], $entry['outcome'] ?? $entry['label']])
        ->all();
}

it('lays a Data Entry day out in blocks, from each start to its pause or finish, on one lane', function () {
    $morgan = dataEntryDay();
    $timeline = DayTimeline::for($morgan, '2026-12-16');

    expect(dayEntries($morgan, '2026-12-16'))->toBe([
        ['09:00', '09:40', 'RFQ2001', 'Paused'],
        ['10:30', '11:15', 'RFQ2001', 'Sent to Finalize'],
        ['11:20', '12:00', 'RFQ2002', 'Sent to Finalize'],
    ])
        ->and($timeline['entries'][0]['detail'])->toBe('Waiting for a price')
        ->and($timeline['lanes'])->toHaveCount(1)
        ->and([$timeline['rfqs'], $timeline['seconds']])->toBe([2, 125 * 60])
        // Placed in hours from midnight, and opened at the first.
        ->and([$timeline['entries'][1]['at'], $timeline['entries'][1]['length'], $timeline['focus']])->toBe([10.5, 0.75, 9.0])
        // Working hours, either side of lunch.
        ->and($timeline['working'])->toEqual([['at' => 8.5, 'length' => 4], ['at' => 13.5, 'length' => 3.5]]);
});

it('shows the day picked on the person\'s Recent activity, with its log', function () {
    $morgan = dataEntryDay();

    test()->actingAs(userWithRole('Admin'))->get(route('admin.users.show', ['user' => $morgan, 'tab' => 'activity', 'day' => '2026-12-16']))->assertOk()
        ->assertSee('id="user-pane-activity" role="tabpanel"', false)
        ->assertSee('Wednesday, Dec 16, 2026')
        ->assertSee('style="--at: 9.0000; --len: 0.6667"', false)
        ->assertSeeInOrder(['Time', 'What happened', '9:00 AM – 9:40 AM', 'RFQ2001', 'Data entry', '40m', 'Paused', 'Waiting for a price', '10:30 AM – 11:15 AM', 'Sent to Finalize', '11:20 AM – 12:00 PM', 'RFQ2002', 'Pocket garden']);
});

it('opens on today, offering the last active day when nothing\'s been done, and takes no later day', function () {
    $morgan = dataEntryDay();
    $page = fn (array $query = []) => test()->actingAs(userWithRole('Admin'))->get(route('admin.users.show', ['user' => $morgan, 'tab' => 'activity'] + $query))->assertOk();

    $page()->assertSee('Friday, Dec 18, 2026')
        ->assertSee('Nothing done on any RFQ on this day.')
        ->assertSee(e(route('admin.users.show', ['user' => $morgan, 'tab' => 'activity', 'day' => '2026-12-16'])), false)
        ->assertSee('Go to Wed, Dec 16, 2026');

    foreach (['2026-12-25', '2026-02-31', 'nonsense'] as $day) {
        expect($page(['day' => $day])->viewData('dayTimeline')['day'])->toBe('2026-12-18');
    }

    expect($page(['day' => ['2026-12-16']])->viewData('dayTimeline')['day'])->toBe('2026-12-18')
        ->and($page(['day' => '2026-12-01'])->viewData('lastActiveDay'))->toBeNull();
});

it('puts parts worked on at once on lanes of their own, counting the time once, and cuts at midnight', function () {
    $riley = userWithRole('Sourcing');
    dayClock('2026-12-16 15:00');
    $long = splitAmong(Rfq::factory()->create(['rfq_number' => 'RFQ3001', 'created_by' => null]), [1 => $riley]);
    dayClock('2026-12-16 16:00');
    $short = splitAmong(Rfq::factory()->create(['rfq_number' => 'RFQ3002', 'created_by' => null]), [1 => $riley]);
    dayClock('2026-12-16 16:30');
    $short->refresh()->completeSourcingPart(1);
    dayClock('2026-12-17 09:00');
    $long->refresh()->completeSourcingPart(1);

    $wednesday = DayTimeline::for($riley, '2026-12-16');
    $thursday = DayTimeline::for($riley, '2026-12-17');

    expect($wednesday['lanes'])->toHaveCount(2)
        // 15:00–17:00 between the two of them.
        ->and($wednesday['seconds'])->toBe(2 * 3600)
        ->and(dayEntries($riley, '2026-12-16'))->toBe([['15:00', '00:00', 'RFQ3001', 'Went on after this day'], ['16:00', '16:30', 'RFQ3002', 'Assigned to Data Entry']])
        ->and(dayEntries($riley, '2026-12-17'))->toBe([['00:00', '09:00', 'RFQ3001', 'Assigned to Data Entry']])
        ->and($thursday['entries'][0]['startedBefore'])->toBeTrue()
        // Carried over from the day before, so it opens at their working hours.
        ->and($thursday['focus'])->toBe(8.5);
});

it('runs what they\'re on now up to now, today', function () {
    $morgan = userWithRole('Data Entry');
    dayClock('2026-12-16 09:00');
    startDataEntryOn(timelinePartForDataEntry('RFQ2001'), 1, $morgan);
    dayClock('2026-12-16 09:30');
    $timeline = DayTimeline::for($morgan, '2026-12-16');

    expect(dayEntries($morgan, '2026-12-16'))->toBe([['09:00', '09:30', 'RFQ2001', 'Still on it']])
        ->and([$timeline['entries'][0]['running'], $timeline['now']])->toBe([true, 9.5]);
});

it('pins what else they did at its moment, and an RFQ they created', function () {
    $bailey = userWithRole('Business Development');
    $ops = userWithRole('HBDs Operations');
    dayClock('2026-12-16 09:15');
    $rfq = Rfq::factory()->create(['rfq_number' => 'RFQ4001', 'created_by' => $bailey->id]);
    splitAmong($rfq, [1 => userWithRole('Sourcing')]);
    dayClock('2026-12-16 10:00');
    $rfq->refresh()->changeStatus(Rfq::ON_HOLD, $ops, 'Customer is away');

    expect(dayEntries($bailey, '2026-12-16'))->toBe([['09:15', null, 'RFQ4001', 'Created']])
        ->and(dayEntries($ops, '2026-12-16'))->toBe([['10:00', null, 'RFQ4001', 'Put on hold']])
        // Their part of it, stopped by that hold.
        ->and(dayEntries($rfq->refresh()->assigneeForPart(1), '2026-12-16'))->toBe([['09:15', '10:00', 'RFQ4001', 'Put on hold']]);
});

it('names the RFQs without linking to them for someone who can\'t open them', function () {
    $morgan = dataEntryDay();
    $hr = User::factory()->create()->assignRole('HR Executive');
    $url = route('admin.rfqs.show', Rfq::query()->where('rfq_number', 'RFQ2001')->sole());
    $query = ['user' => $morgan, 'tab' => 'activity', 'day' => '2026-12-16'];

    test()->actingAs($hr)->get(route('admin.users.show', $query))->assertOk()->assertSee('RFQ2001')->assertDontSee('href="'.$url, false);
    test()->actingAs(userWithRole('Admin'))->get(route('admin.users.show', $query))->assertSee('href="'.$url, false);
});
