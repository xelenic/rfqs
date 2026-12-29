<?php

use App\Models\Rfq;
use App\Models\Setting;
use App\Models\User;
use App\PerformanceReports;
use App\Spreadsheet;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Spatie\Permission\Models\Role;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    foreach ([...Rfq::WORKFLOW_ROLES, 'Admin', 'HR Executive'] as $role) {
        Role::findOrCreate($role);
    }
});

/**
 * Travels to $at ("Y-m-d H:i") in Colombo — working hours 08:30–17:00 on
 * weekdays, lunch 12:30–13:30.
 */
function dayReportClock(string $at): void
{
    test()->travelTo(CarbonImmutable::parse($at, Setting::DEFAULT_TIMEZONE));
}

/**
 * Riley Chen's first days of December 2026 (the 1st a Tuesday), with Sam
 * Rivera beside them:
 *
 * - RFQ8001 (Critical): given on the 1st at 08:30, sourced in 30 minutes,
 *   finalized at 10:00.
 * - RFQ8002 (Critical): given on the 1st at 08:30, sourced on the 2nd at
 *   12:00 — past its two hours — and finalized at 14:00.
 * - RFQ8003 (Low): given on the 3rd, finalized, then Senior Operations
 *   rejects it back at 11:00 — no longer finalized.
 * - RFQ8004 (Low): given on the 3rd, finalized, approved, then the Head of
 *   Business Development returns it for changes — not a rejection, but no
 *   longer finalized either.
 * - RFQ8005: Sam's, finalized on the 1st — not Riley's.
 *
 * @return array{riley: User, sam: User}
 */
function decemberSourcingWork(): array
{
    $riley = tap(userWithRole('Sourcing'))->update(['name' => 'Riley Chen']);
    $sam = tap(userWithRole('Sourcing'))->update(['name' => 'Sam Rivera']);
    [$ops, $head, $dataEntry] = [userWithRole('HBDs Operations'), userWithRole('Head of Business Development'), userWithRole('Data Entry')];

    dayReportClock('2026-12-01 08:30');
    $quick = splitAmong(Rfq::factory()->create(['rfq_number' => 'RFQ8001', 'priority_level' => 'Critical']), [1 => $riley]);
    $late = splitAmong(Rfq::factory()->create(['rfq_number' => 'RFQ8002', 'priority_level' => 'Critical']), [1 => $riley]);
    $sams = splitAmong(Rfq::factory()->create(['rfq_number' => 'RFQ8005', 'priority_level' => 'Low']), [1 => $sam]);

    dayReportClock('2026-12-01 09:00');
    foreach ([$quick, $sams] as $rfq) {
        $rfq->refresh()->completeSourcingPart(1);
        $rfq->refresh()->completeDataEntryPart(1, $dataEntry);
    }
    dayReportClock('2026-12-01 10:00');
    $quick->refresh()->finalizePart(1);
    $sams->refresh()->finalizePart(1);

    dayReportClock('2026-12-02 12:00');
    $late->refresh()->completeSourcingPart(1);
    $late->refresh()->completeDataEntryPart(1, $dataEntry);
    dayReportClock('2026-12-02 14:00');
    $late->refresh()->finalizePart(1);

    dayReportClock('2026-12-03 08:30');
    $rejected = splitAmong(Rfq::factory()->create(['rfq_number' => 'RFQ8003', 'priority_level' => 'Low']), [1 => $riley]);
    $returned = splitAmong(Rfq::factory()->create(['rfq_number' => 'RFQ8004', 'priority_level' => 'Low']), [1 => $riley]);
    dayReportClock('2026-12-03 09:00');
    foreach ([$rejected, $returned] as $rfq) {
        $rfq->refresh()->completeSourcingPart(1);
        $rfq->refresh()->completeDataEntryPart(1, $dataEntry);
        $rfq->refresh()->finalizePart(1);
    }
    dayReportClock('2026-12-03 11:00');
    $rejected->refresh()->rejectPartToStage(1, 'sourcing', 'Wrong supplier', $ops, 'senior_ops_review');
    $returned->refresh()->approveSeniorOpsPart(1, $ops);
    $returned->refresh()->rejectPartToStage(1, 'sourcing', 'Check the freight', $head, 'head_of_bd_review', asReturn: true);

    dayReportClock('2027-01-05 12:00');

    return compact('riley', 'sam');
}

it('counts each day\'s RFQs received, completed, overdue and rejected, and adds up to the Sourcing KPI', function () {
    ['riley' => $riley] = decemberSourcingWork();

    $report = (new PerformanceReports)->sourcingDayReport($riley, '2026-12-01', '2026-12-31');
    $days = $report['days']->keyBy('date');
    $figures = fn (string $day) => [$days[$day]['received'], $days[$day]['completed'], $days[$day]['overdue'], $days[$day]['rejected']];

    expect($figures('2026-12-01'))->toBe([2, 1, 0, 0])
        // Sourced past its target: overdue the day it was finished.
        ->and($figures('2026-12-02'))->toBe([0, 1, 1, 0])
        // A rejection counts; a Return for changes doesn't. Both are with
        // them again, so neither is completed until it's finalized again.
        ->and($figures('2026-12-03'))->toBe([2, 0, 0, 1])
        ->and($figures('2026-12-04'))->toBe([0, 0, 0, 0])
        // A weekend with nothing in it isn't listed.
        ->and($days->has('2026-12-05'))->toBeFalse()
        ->and(array_intersect_key($report['total'], array_flip(['received', 'completed', 'overdue', 'rejected'])))
        ->toBe(['received' => 4, 'completed' => 2, 'overdue' => 1, 'rejected' => 1]);

    $numbers = fn (string $figure) => Rfq::query()->whereKey($report['total']['ids'][$figure])->orderBy('rfq_number')->pluck('rfq_number')->all();
    expect($numbers('overdue'))->toBe(['RFQ8002'])
        ->and($numbers('rejected'))->toBe(['RFQ8003']);

    // The month's KPI row says the same.
    $kpi = (new PerformanceReports)->sourcingKpi(collect([$riley]), '2026-12')['rows']->first();
    expect([$kpi['received'], $kpi['completed'], $kpi['overdue'], $kpi['rejected']])->toBe([4, 2, 1, 1]);
});

it('counts a part still with them past its target as overdue today', function () {
    $riley = tap(userWithRole('Sourcing'))->update(['name' => 'Riley Chen']);

    dayReportClock('2026-12-28 08:30');
    splitAmong(Rfq::factory()->create(['rfq_number' => 'RFQ8101', 'priority_level' => 'Critical']), [1 => $riley]);
    dayReportClock('2026-12-29 10:00');

    $report = (new PerformanceReports)->sourcingDayReport($riley, '2026-12-28', '2026-12-29');

    expect($report['days']->pluck('overdue', 'date')->all())->toBe(['2026-12-28' => 0, '2026-12-29' => 1])
        ->and($report['days']->pluck('received', 'date')->all())->toBe(['2026-12-28' => 1, '2026-12-29' => 0]);

    // Yesterday alone: not overdue there, as it isn't finished.
    expect((new PerformanceReports)->sourcingDayReport($riley, '2026-12-28', '2026-12-28')['total']['overdue'])->toBe(0);
});

it('shows a Sourcing member their own report, today by default, with the RFQ numbers', function () {
    ['riley' => $riley, 'sam' => $sam] = decemberSourcingWork();

    $today = test()->actingAs($riley)->get(route('admin.sourcing-report.index'))->assertOk();
    expect([$today->viewData('from'), $today->viewData('to')])->toBe(['2027-01-05', '2027-01-05']);

    test()->actingAs($riley)->get(route('admin.sourcing-report.index', ['from' => '2026-12-01', 'to' => '2026-12-03']))->assertOk()
        ->assertSeeInOrder(['01-12-2026 to 03-12-2026', 'data-total="received"', '4', 'Received', 'data-total="completed"', '2', 'Completed', 'Day by day', '01-12-2026', 'RFQ8001', 'RFQ8002', '02-12-2026', 'RFQ8002', '03-12-2026', 'RFQ8003'], false)
        ->assertSee('Download Excel')
        ->assertDontSee('RFQ8005');

    // Sam's own is Sam's.
    test()->actingAs($sam)->get(route('admin.sourcing-report.index', ['from' => '2026-12-01', 'to' => '2026-12-03']))->assertOk()
        ->assertSee('RFQ8005')->assertDontSee('RFQ8001');

    foreach (['HBDs Operations', 'Admin', 'Data Entry'] as $role) {
        test()->actingAs(userWithRole($role))->get(route('admin.sourcing-report.index'))->assertForbidden();
    }
});

it('downloads the report as a workbook, a row a day and the total, with the RFQ numbers', function () {
    ['riley' => $riley] = decemberSourcingWork();

    $response = test()->actingAs($riley)->get(route('admin.sourcing-report.export', ['from' => '2026-12-01', 'to' => '2026-12-03']))->assertOk();
    expect($response->headers->get('content-disposition'))->toContain('daily-rfq-report-riley-chen-2026-12-01-to-2026-12-03.xlsx');

    $rows = array_values(Spreadsheet::rows($response->getFile()->getPathname(), 'xlsx', 100));

    expect($rows[0][0])->toBe('Daily RFQ Report · Riley Chen · 01-12-2026 to 03-12-2026')
        ->and(array_slice($rows[1], 0, 5))->toBe(['Date', 'RFQs received', 'RFQs completed', 'Overdue RFQs', 'Rejected RFQs'])
        ->and(array_map('strval', array_slice($rows[2], 0, 5)))->toBe(['01-12-2026', '2', '1', '0', '0'])
        ->and($rows[2][5])->toBe('RFQ8001, RFQ8002')
        ->and(array_map('strval', array_slice($rows[4], 0, 5)))->toBe(['03-12-2026', '2', '0', '0', '1'])
        ->and($rows[4][8])->toBe('RFQ8003')
        ->and(array_map('strval', array_slice($rows[5], 0, 5)))->toBe(['Total', '4', '2', '1', '1']);
});
