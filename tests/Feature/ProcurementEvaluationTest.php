<?php

use App\EvaluationRatings;
use App\Models\ProcurementEvaluation;
use App\Models\Rfq;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SourcingDayFigure;
use App\Models\User;
use App\Spreadsheet;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Spatie\Permission\Models\Permission;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    foreach ([...Rfq::WORKFLOW_ROLES, 'Admin', 'HR Executive', 'Operation Assistant Trainee'] as $role) {
        Role::findOrCreate($role);
    }
});

/**
 * Travels to $at ("Y-m-d H:i") in Colombo — working hours 08:30–17:00 on
 * weekdays, lunch 12:30–13:30.
 */
function evaluationClock(string $at): void
{
    test()->travelTo(CarbonImmutable::parse($at, Setting::DEFAULT_TIMEZONE));
}

/**
 * Someone in Sourcing called $name, who joined on $joinedOn and was made
 * permanent on $permanentOn (or neither said).
 */
function evaluationMember(string $name, ?string $joinedOn = null, ?string $permanentOn = null): User
{
    $member = userWithRole('Sourcing');
    $member->forceFill(['name' => $name, 'joined_on' => $joinedOn, 'permanent_on' => $permanentOn])->save();

    return $member;
}

/**
 * $person's evaluation for $month, as $viewer (Admin by default) sees it.
 *
 * @return array<string, mixed>
 */
function evaluationOf(User $person, string $month, ?User $viewer = null): array
{
    return test()->actingAs($viewer ?? userWithRole('Admin'))
        ->get(route('admin.reports.procurement-evaluation', ['person' => $person->id, 'month' => $month]))
        ->assertOk()
        ->viewData('evaluation');
}

/**
 * Riley Chen's September (joined long before, employee 007): RFQ8001
 * (Critical, 10 items) and RFQ8002 (Low, 4 items), both received at 08:30 on
 * the 1st and finalized at 10:00 — the first approved by the General
 * Manager, so won — and 200 successful and 3 unattended supplier calls
 * entered. Ends on 28 November.
 */
function septemberEvaluationWork(): User
{
    $riley = evaluationMember('Riley Chen', '2026-01-05');
    $riley->forceFill(['employee_number' => '007'])->save();
    [$ops, $head, $assistant, $gm, $dataEntry] = [userWithRole('HBDs Operations'), userWithRole('Head of Business Development'), userWithRole('GMs Operations'), userWithRole('General Manager'), userWithRole('Data Entry')];

    evaluationClock('2026-09-01 08:30');
    $won = splitAmong(Rfq::factory()->create(['rfq_number' => 'RFQ8001', 'priority_level' => 'Critical', 'number_of_items' => 10]), [1 => $riley]);
    $other = splitAmong(Rfq::factory()->create(['rfq_number' => 'RFQ8002', 'priority_level' => 'Low', 'number_of_items' => 4]), [1 => $riley]);

    evaluationClock('2026-09-01 09:00');
    foreach ([$won, $other] as $rfq) {
        $rfq->refresh()->completeSourcingPart(1);
        $rfq->refresh()->completeDataEntryPart(1, $dataEntry);
    }

    evaluationClock('2026-09-01 10:00');
    foreach ([$won, $other] as $rfq) {
        $rfq->refresh()->finalizePart(1);
    }
    $won->refresh()->approveSeniorOpsPart(1, $ops);
    $won->refresh()->approveHeadOfBdPart(1, $head);
    $won->refresh()->recordGmAssistantPart(1, $assistant);

    evaluationClock('2026-09-01 11:00');
    $won->refresh()->approveGmPart(1, $gm);

    SourcingDayFigure::factory()->create(['user_id' => $riley->id, 'day' => '2026-09-01', 'successful_calls' => 200, 'unanswered_calls' => null, 'unattended_calls' => 3, 'expected_rfqs' => null]);

    evaluationClock('2026-11-28 12:00');

    return $riley;
}

// ---- Item b: expected RFQs, and the permanent rate -------------------------------

it('expects the permanent rate from the day someone was made permanent, whatever their tier, and says how b adds up', function () {
    evaluationClock('2026-11-28 12:00');
    $kasun = evaluationMember('Kasun Perera', '2026-01-05', '2026-09-16');
    $nimali = evaluationMember('Nimali Silva', '2026-09-01', '2026-09-03');
    $veteran = evaluationMember('Veteran', '2026-01-05');

    // September 2026 has 22 weekdays. Kasun: the 1st–15th (11 days) past the tiers at 3, then 11 permanent at 2.
    $evaluation = evaluationOf($kasun, '2026-09');
    expect([$evaluation['row']['days'], $evaluation['row']['expected']])->toBe([22, 55])
        ->and($evaluation['row']['segments'])->toBe([
            ['label' => 'After 60 working days', 'rate' => 3, 'days' => 11],
            ['label' => 'Permanent — probation over', 'rate' => 2, 'days' => 11],
        ])
        // Nimali: their first two working days at 0, then permanent at 2 — not the 1 of days 3–5.
        ->and(evaluationOf($nimali, '2026-09')['row']['segments'])->toBe([
            ['label' => 'Working days 1–2', 'rate' => 0, 'days' => 2],
            ['label' => 'Permanent — probation over', 'rate' => 2, 'days' => 20],
        ])
        ->and(evaluationOf($veteran, '2026-09')['row']['expected'])->toBe(66);

    test()->actingAs(userWithRole('Admin'))->get(route('admin.reports.procurement-evaluation', ['person' => $kasun->id, 'month' => '2026-09']))
        ->assertSeeText('11 days × 3 (After 60 working days) + 11 days × 2 (Permanent — probation over). Joined Jan 05, 2026 · permanent from Sep 16, 2026.')
        ->assertSeeText('After completion of the probation period');

    // The Sourcing KPI report expects the same; and the rate is Admin's to set.
    $kpiRows = test()->actingAs(userWithRole('Admin'))->get(route('admin.reports.sourcing-kpi', ['month' => '2026-09']))->viewData('report')['rows'];
    expect($kpiRows->firstWhere('user.id', $kasun->id)['expected'])->toBe(55);

    Setting::putKpiPermanentRate(1);

    expect(evaluationOf($kasun, '2026-09')['row']['expected'])->toBe(44);
});

// ---- The form ---------------------------------------------------------------------

it('lays out a Sourcing member\'s month as the evaluation form: items a to o, rated, with the sign-off', function () {
    $riley = septemberEvaluationWork();

    $evaluation = evaluationOf($riley, '2026-09');
    $row = $evaluation['row'];

    expect([$row['days'], $row['expected'], $row['received'], $row['completed'], $row['rateOfExpected'], $row['rateOfReceived']])->toBe([22, 66, 2, 2, 3.03, 100.0])
        ->and([$row['callsPerDay'], $row['won'], $row['winRate'], $row['unattendedCalls'], $row['items'], $row['rejected'], $row['overdue']])->toBe([9.09, 1, 50.0, 3, 14, 0, 0])
        // o: (2 completed − 0 overdue) − 66 expected.
        ->and($row['targetExceeded'])->toBe(-64)
        ->and($row['entered'])->toBe([])
        ->and($evaluation['averageHours'])->toBe(1.5)
        ->and($evaluation['number'])->toBe('PE-202609-'.str_pad((string) $riley->id, 4, '0', STR_PAD_LEFT))
        ->and($evaluation['ratings'])->toBe([
            'rateOfExpected' => 0,
            'rateOfReceived' => 5,
            'callsPerDay' => 1,
            'winRate' => 5,
            'average' => 5,
        ]);

    test()->actingAs(userWithRole('HR Executive'))->get(route('admin.reports.procurement-evaluation', ['person' => $riley->id, 'month' => '2026-09']))
        ->assertOk()
        ->assertSeeText('Procurement Evaluation Report')
        ->assertSeeText($evaluation['number'])
        ->assertSeeText('Procurement Department')
        ->assertSeeText('September 2026')
        ->assertSee('<td>007</td>', false)
        ->assertSeeText('3.03%')
        ->assertSeeText('1.50 hours')
        ->assertSeeText('−64')
        ->assertSeeText('Unacceptable')
        ->assertSeeText('Exceptional')
        // As the business's form has the sign-off, until an Admin changes it.
        ->assertSeeText('Junior Sourcing Assistant')
        ->assertSeeText('Janani Silva')
        ->assertSeeText('Senior Operations Assistant')
        ->assertSeeText('Shashikala Edirisinghe');

    // Without anyone picked: the first in Sourcing, this month.
    $page = test()->actingAs(userWithRole('Admin'))->get(route('admin.reports.procurement-evaluation'))->assertOk();
    expect($page->viewData('person')->is($riley))->toBeTrue()
        ->and($page->viewData('month'))->toBe('2026-11');
});

it('doesn\'t rate what there\'s nothing to rate', function () {
    evaluationClock('2026-11-28 12:00');
    $newcomer = evaluationMember('Newcomer', '2026-09-28');

    // Three working days, the first two expecting nothing; nothing received or finalized.
    $evaluation = evaluationOf($newcomer, '2026-09');

    expect([$evaluation['row']['days'], $evaluation['row']['expected']])->toBe([3, 1])
        ->and($evaluation['ratings'])->toBe([
            'rateOfExpected' => 0,
            'rateOfReceived' => null,
            'callsPerDay' => 0,
            'winRate' => null,
            'average' => null,
        ])
        ->and($evaluation['averageHours'])->toBeNull();
});

// ---- Figures entered by hand ------------------------------------------------------

it('puts the figures entered by hand in place of the system\'s, on the evaluation, the KPI report and its workbook', function () {
    $riley = septemberEvaluationWork();
    $hr = userWithRole('HR Executive');
    $enter = fn (array $figures) => test()->actingAs($hr)->put(route('admin.reports.procurement-evaluation.update'), ['person' => $riley->id, 'month' => '2026-09'] + $figures);

    $enter(['working_days' => 20, 'calls_per_day' => '18.5', 'winning_quotations' => 2, 'winning_rate' => '', 'unattended_calls' => 7])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('admin.reports.procurement-evaluation', ['person' => $riley->id, 'month' => '2026-09']));

    $saved = ProcurementEvaluation::query()->sole();
    expect([$saved->working_days, $saved->calls_per_day, $saved->winning_quotations, $saved->winning_rate, $saved->unattended_calls, $saved->updated_by])
        ->toBe([20, 18.5, 2, null, 7, $hr->id]);

    $evaluation = evaluationOf($riley, '2026-09');
    $row = $evaluation['row'];

    expect([$row['days'], $row['callsPerDay'], $row['won'], $row['winRate'], $row['unattendedCalls']])->toBe([20, 18.5, 2, 100.0, 7])
        ->and($row['entered'])->toBe(['days', 'callsPerDay', 'won', 'unattendedCalls'])
        // What the system counted stays to hand — its calls a day over the 20 days entered.
        ->and($row['system'])->toBe(['days' => 22, 'callsPerDay' => 10.0, 'won' => 1, 'winRate' => 100.0, 'unattendedCalls' => 3])
        // b still goes day by day through the month.
        ->and($row['expected'])->toBe(66)
        ->and($evaluation['ratings']['callsPerDay'])->toBe(4)
        ->and($evaluation['ratings']['winRate'])->toBe(5);

    $kpi = test()->actingAs(userWithRole('Admin'))->get(route('admin.reports.sourcing-kpi', ['month' => '2026-09']))->assertOk()
        ->assertSee('Entered on the evaluation — the system\'s figure is 22')
        ->assertSee(route('admin.reports.procurement-evaluation', ['person' => $riley->id, 'month' => '2026-09']));
    $report = $kpi->viewData('report');

    expect([$report['rows'][0]['days'], $report['rows'][0]['won'], $report['rows'][0]['callsPerDay']])->toBe([20, 2, 18.5])
        ->and([$report['total']['days'], $report['total']['callsPerDay'], $report['total']['winRate'], $report['total']['targetExceeded']])->toBe([20, 18.5, 100.0, -64]);

    // A winning rate entered is used as it is, and written to the workbook as it is.
    $enter(['working_days' => 20, 'calls_per_day' => '18.5', 'winning_quotations' => 2, 'winning_rate' => '12.5', 'unattended_calls' => 7])->assertSessionHasNoErrors();

    $evaluation = evaluationOf($riley, '2026-09');
    expect($evaluation['row']['winRate'])->toBe(12.5)
        ->and($evaluation['ratings']['winRate'])->toBe(3);

    $path = test()->actingAs(userWithRole('Admin'))->get(route('admin.reports.sourcing-kpi.export', ['month' => '2026-09']))->assertOk()
        ->baseResponse->getFile()->getPathname();
    $zip = new ZipArchive;
    $zip->open($path);
    $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();

    expect(Spreadsheet::rows($path, 'xlsx', 10)[3][13])->toBe('12.5')
        ->and($sheet)->toContain('<c r="N3"><v>12.5</v></c>')
        ->not->toContain('ROUND(M3/E3*100,2)');
    unlink($path);

    // Every box blank: back to the system's figures, and nothing kept.
    $enter(['working_days' => '', 'calls_per_day' => '', 'winning_quotations' => '', 'winning_rate' => '', 'unattended_calls' => ''])->assertSessionHasNoErrors();

    expect(ProcurementEvaluation::query()->count())->toBe(0)
        ->and(evaluationOf($riley, '2026-09')['row']['days'])->toBe(22);
});

it('lets only those with the permission enter figures, for someone in Sourcing and a month that has begun', function () {
    $riley = septemberEvaluationWork();
    $ops = userWithRole('HBDs Operations');
    $put = fn (User $by, array $data) => test()->actingAs($by)->put(route('admin.reports.procurement-evaluation.update'), $data + ['person' => $riley->id, 'month' => '2026-09']);

    $put($riley, ['working_days' => 20])->assertForbidden();
    test()->actingAs($riley)->get(route('admin.reports.procurement-evaluation'))->assertForbidden();

    $put($ops, ['person' => $ops->id])->assertSessionHasErrorsIn('evaluation', ['person']);
    $put($ops, ['month' => '2026-12'])->assertSessionHasErrorsIn('evaluation', ['month']);
    $put($ops, ['month' => 'September'])->assertSessionHasErrorsIn('evaluation', ['month']);
    $put($ops, ['working_days' => 40, 'calls_per_day' => '10.555', 'winning_rate' => '101', 'winning_quotations' => '1.5'])
        ->assertSessionHasErrorsIn('evaluation', ['working_days', 'calls_per_day', 'winning_rate', 'winning_quotations']);

    expect(ProcurementEvaluation::query()->count())->toBe(0);

    $put($ops, ['working_days' => 21])->assertSessionHasNoErrors();
    expect(ProcurementEvaluation::query()->sole()->working_days)->toBe(21);

    // The boxes show only to those who can save them.
    test()->actingAs($ops)->get(route('admin.reports.procurement-evaluation', ['person' => $riley->id, 'month' => '2026-09']))->assertSee('Figures entered by hand');

    Role::findByName('HR Executive')->revokePermissionTo('reports.evaluation-figures');
    $hr = userWithRole('HR Executive');
    test()->actingAs($hr)->get(route('admin.reports.procurement-evaluation', ['person' => $riley->id, 'month' => '2026-09']))->assertOk()->assertDontSee('Figures entered by hand');
    $put($hr, ['working_days' => 20])->assertForbidden();
});

it('lets the PE No. be given by hand, each only once, and blank brings the form\'s own back', function () {
    $riley = septemberEvaluationWork();
    $sam = evaluationMember('Sam Rivera');
    $ops = userWithRole('HBDs Operations');
    $own = fn (User $person, string $month = '2026-09') => 'PE-'.str_replace('-', '', $month).'-'.str_pad((string) $person->id, 4, '0', STR_PAD_LEFT);
    $put = fn (User $by, User $for, ?string $number, string $month = '2026-09') => test()->actingAs($by)
        ->put(route('admin.reports.procurement-evaluation.number'), ['person' => $for->id, 'month' => $month, 'number' => $number]);

    $put($riley, $riley, 'PE-0001/2026')->assertForbidden();

    $put($ops, $riley, '  PE-0001/2026 ')->assertSessionHasNoErrors()->assertRedirect(route('admin.reports.procurement-evaluation', ['person' => $riley->id, 'month' => '2026-09']));
    $evaluation = evaluationOf($riley, '2026-09');
    expect([$evaluation['number'], $evaluation['numberGiven'], $evaluation['defaultNumber']])->toBe(['PE-0001/2026', true, $own($riley)])
        // A number isn't a figure: nothing's entered in the system's place.
        ->and($evaluation['row']['entered'])->toBe([]);
    test()->actingAs($ops)->get(route('admin.reports.procurement-evaluation', ['person' => $riley->id, 'month' => '2026-09']))
        ->assertSeeText('PE-0001/2026')
        ->assertSee('id="evaluationNumberForm"', false);

    // Each only once: not another's given number, nor the form's own for another evaluation.
    $put($ops, $sam, 'PE-0001/2026')->assertSessionHasErrorsIn('evaluationNumber', ['number']);
    $put($ops, $sam, $own($riley))->assertSessionHasErrorsIn('evaluationNumber', ['number']);
    $put($ops, $riley, 'PE-0001/2026', '2026-10')->assertSessionHasErrorsIn('evaluationNumber', ['number']);
    $put($ops, $sam, 'PE <script>')->assertSessionHasErrorsIn('evaluationNumber', ['number']);
    $put($ops, $sam, str_repeat('A', 41))->assertSessionHasErrorsIn('evaluationNumber', ['number']);
    $put($ops, $sam, 'PE-1', '2027-01')->assertSessionHasErrorsIn('evaluationNumber', ['month']);
    expect(evaluationOf($sam, '2026-09')['number'])->toBe($own($sam));

    // Figures entered stay when the number goes back to the form's own; with neither, nothing's kept.
    ProcurementEvaluation::record($riley->id, '2026-09', ['working_days' => 21], $ops);
    $put($ops, $riley, $own($riley))->assertSessionHasNoErrors();
    expect(ProcurementEvaluation::query()->sole()->only(['number', 'working_days']))->toBe(['number' => null, 'working_days' => 21])
        ->and(evaluationOf($riley, '2026-09')['numberGiven'])->toBeFalse();

    $put($ops, $sam, 'Q4-SR-17')->assertSessionHasNoErrors();
    $put($ops, $sam, '')->assertSessionHasNoErrors();
    expect(ProcurementEvaluation::query()->where('user_id', $sam->id)->exists())->toBeFalse()
        ->and(evaluationOf($sam, '2026-09')['number'])->toBe($own($sam));

    // Those who can't change it don't see the box.
    Role::findByName('HR Executive')->revokePermissionTo('reports.evaluation-figures');
    test()->actingAs(userWithRole('HR Executive'))->get(route('admin.reports.procurement-evaluation', ['person' => $riley->id, 'month' => '2026-09']))
        ->assertOk()->assertDontSee('id="evaluationNumberForm"', false);
});

// ---- The ratings ------------------------------------------------------------------

it('rates each item as the form\'s rating structure does', function (string $measure, float $figure, int $level) {
    expect(call_user_func([EvaluationRatings::class, $measure], $figure))->toBe($level);
})->with([
    'completed 79.99%' => ['completedRate', 79.99, 0],
    'completed 80%' => ['completedRate', 80, 1],
    'completed 90.5%, between bands' => ['completedRate', 90.5, 1],
    'completed 91%' => ['completedRate', 91, 2],
    'completed 95%' => ['completedRate', 95, 3],
    'completed 98%' => ['completedRate', 98, 4],
    'completed 99.9%' => ['completedRate', 99.9, 4],
    'completed 100%' => ['completedRate', 100, 5],
    'completed 120%' => ['completedRate', 120, 5],
    '7.9 calls' => ['callsPerDay', 7.9, 0],
    '8 calls' => ['callsPerDay', 8, 1],
    '10 calls' => ['callsPerDay', 10, 2],
    '15 calls' => ['callsPerDay', 15, 3],
    '18 calls' => ['callsPerDay', 18, 4],
    '20 calls' => ['callsPerDay', 20, 4],
    '20.5 calls' => ['callsPerDay', 20.5, 5],
    'won 0%' => ['winRate', 0, 0],
    'won 0.5%' => ['winRate', 0.5, 1],
    'won 5%' => ['winRate', 5, 1],
    'won 6%' => ['winRate', 6, 2],
    'won 9%' => ['winRate', 9, 3],
    'won 15%' => ['winRate', 15, 4],
    'won 25%' => ['winRate', 25, 4],
    'won 25.1%' => ['winRate', 25.1, 5],
    '7.9 hours' => ['completionHours', 7.9, 5],
    '8 hours' => ['completionHours', 8, 4],
    '16 hours' => ['completionHours', 16, 3],
    '24 hours' => ['completionHours', 24, 2],
    '28 hours' => ['completionHours', 28, 1],
    '32 hours' => ['completionHours', 32, 0],
]);

// ---- Where it's set up --------------------------------------------------------------

it('lets HR Executive give the day someone was made permanent, no earlier than they joined', function () {
    Permission::findOrCreate('users.view');
    Permission::findOrCreate('users.edit');
    Role::findByName('HR Executive')->givePermissionTo(['users.view', 'users.edit']);
    $hr = userWithRole('HR Executive');
    $riley = evaluationMember('Riley Chen', '2026-01-05');
    $update = fn (array $data) => test()->actingAs($hr)->put(route('admin.users.update', $riley), $data + ['name' => 'Riley Chen', 'email' => $riley->email, 'roles' => ['Sourcing']]);

    $update(['joined_on' => '2026-01-05', 'permanent_on' => '2026-01-04'])->assertSessionHasErrorsIn('edit', ['permanent_on']);
    expect($riley->refresh()->permanent_on)->toBeNull();

    $update(['joined_on' => '2026-01-05', 'permanent_on' => '2026-07-01'])->assertSessionHasNoErrors();
    expect($riley->refresh()->permanent_on->toDateString())->toBe('2026-07-01');

    test()->actingAs($hr)->get(route('admin.users.show', $riley))->assertOk()
        ->assertSeeText('Permanent from')
        ->assertSeeText('Jul 01, 2026')
        ->assertSee('data-permanent-on="2026-07-01"', false);

    // A form without it leaves it be; a blank one takes it off.
    $update(['joined_on' => '2026-01-05']);
    expect($riley->refresh()->permanent_on->toDateString())->toBe('2026-07-01');

    $update(['joined_on' => '2026-01-05', 'permanent_on' => '']);
    expect($riley->refresh()->permanent_on)->toBeNull();
});

it('lets an Admin set the permanent rate and who signs the evaluation', function () {
    $riley = septemberEvaluationWork();
    $admin = userWithRole('Admin');

    test()->actingAs($admin)->get(route('admin.settings.edit', ['tab' => 'kpi']))->assertOk()
        ->assertSeeText('Once permanent')
        ->assertSeeText('Evaluation sign-off')
        ->assertSee('value="Janani Silva"', false);

    test()->actingAs($admin)->patch(route('admin.settings.kpi'), ['settled_rate' => 3, 'permanent_rate' => 25])->assertSessionHasErrorsIn('kpi', ['permanent_rate']);
    test()->actingAs($admin)->patch(route('admin.settings.kpi'), ['settled_rate' => 3, 'permanent_rate' => 1])->assertSessionHasNoErrors();
    expect(Setting::kpiPermanentRate())->toBe(1);

    test()->actingAs($admin)->patch(route('admin.settings.evaluation-sign-off'), [
        'designation' => 'Sourcing Assistant',
        'signers' => [['name' => 'Nimal Perera', 'designation' => ''], ['name' => '', 'designation' => '']],
    ])->assertSessionHasErrorsIn('signOff', ['signers.0.designation']);

    test()->actingAs($admin)->patch(route('admin.settings.evaluation-sign-off'), [
        'designation' => ' Sourcing Assistant ',
        'signers' => [['name' => 'Nimal Perera', 'designation' => 'Operations Manager'], ['name' => '', 'designation' => ''], ['name' => 'Dilini Fernando', 'designation' => 'HR Manager']],
    ])->assertSessionHasNoErrors();

    expect(Setting::evaluationSignOff())->toBe([
        'designation' => 'Sourcing Assistant',
        'signers' => [
            ['name' => 'Nimal Perera', 'designation' => 'Operations Manager'],
            ['name' => 'Dilini Fernando', 'designation' => 'HR Manager'],
        ],
    ]);

    test()->actingAs($admin)->get(route('admin.reports.procurement-evaluation', ['person' => $riley->id, 'month' => '2026-09']))
        ->assertSeeText('Sourcing Assistant')
        ->assertSeeText('Nimal Perera')
        ->assertSeeText('Dilini Fernando')
        ->assertDontSeeText('Janani Silva');

    test()->actingAs(userWithRole('HR Executive'))->patch(route('admin.settings.evaluation-sign-off'), ['designation' => 'X'])->assertForbidden();
    test()->actingAs(userWithRole('HR Executive'))->patch(route('admin.settings.kpi'), ['settled_rate' => 3, 'permanent_rate' => 2])->assertForbidden();
});
