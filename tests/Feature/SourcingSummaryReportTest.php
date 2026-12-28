<?php

use App\Models\Rfq;
use App\Models\Setting;
use App\Models\SourcingDayFigure;
use App\Models\SourcingExpectedRfq;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    foreach ([...Rfq::WORKFLOW_ROLES, 'Admin', 'HR Executive'] as $role) {
        Role::findOrCreate($role);
    }

    // Monday 5 October 2026, in Colombo.
    test()->travelTo(CarbonImmutable::parse('2026-10-05 16:00', Setting::DEFAULT_TIMEZONE));
});

function summaryUrl(array $query = []): string
{
    return route('admin.reports.sourcing-summary.sheet', $query);
}

/**
 * Riley and Sam in Sourcing. Riley finalized RFQ8101 (10 items), has RFQ8102
 * (5 items) waiting for the customer's clarification, and a part of RFQ8103
 * (8 items), whose other part is Sam's.
 *
 * @return array{riley: User, sam: User, ops: User}
 */
function summaryDay(): array
{
    $riley = tap(userWithRole('Sourcing'))->update(['name' => 'Riley Chen']);
    $sam = tap(userWithRole('Sourcing'))->update(['name' => 'Sam Rivera']);
    $ops = userWithRole('HBDs Operations');

    $finalized = splitAmong(Rfq::factory()->create(['rfq_number' => 'RFQ8101', 'number_of_items' => 10]), [1 => $riley]);
    $waiting = splitAmong(Rfq::factory()->create(['rfq_number' => 'RFQ8102', 'number_of_items' => 5]), [1 => $riley]);
    splitAmong(Rfq::factory()->create(['rfq_number' => 'RFQ8103', 'number_of_items' => 8]), [1 => $riley, 2 => $sam]);

    $finalized->completeSourcingPart(1);
    $finalized->refresh()->completeDataEntryPart(1, userWithRole('Data Entry'));
    $finalized->refresh()->finalizePart(1);
    $waiting->changeStatus(Rfq::ON_HOLD, $ops, 'Asked the customer', true);

    return ['riley' => $riley, 'sam' => $sam, 'ops' => $ops];
}

/**
 * The text of each cell of the row for $name in $table of $html.
 *
 * @return array<int, string>
 */
function summaryCells(string $html, string $table, string $name): array
{
    $row = Str::betweenFirst(Str::after($html, $table), '<td class="fw-semibold text-nowrap">'.$name.'</td>', '</tr>');
    preg_match_all('/<td[^>]*>(.*?)<\/td>/s', $row, $cells);

    return array_map(fn (string $cell) => trim(strip_tags($cell)), $cells[1]);
}

it('shows each person\'s day as the sheet does, worked out from the RFQs, with the total counting each RFQ once', function () {
    ['ops' => $ops] = summaryDay();
    SourcingDayFigure::factory()->create(['user_id' => User::query()->where('name', 'Riley Chen')->value('id'), 'day' => '2026-10-05', 'successful_calls' => 7, 'unanswered_calls' => 2, 'unattended_calls' => 1, 'expected_rfqs' => 4]);
    SourcingDayFigure::factory()->create(['user_id' => User::query()->where('name', 'Sam Rivera')->value('id'), 'day' => '2026-10-05', 'successful_calls' => 3, 'unanswered_calls' => null, 'unattended_calls' => null, 'expected_rfqs' => null]);

    $report = test()->actingAs(userWithRole('HR Executive'))->get(summaryUrl())->assertOk();
    $html = $report->getContent();

    foreach (['RFQ Finalized Successfully', 'Total items in Finalized RFQ', 'No of Pending RFQ', 'Total items in Pending RFQ', 'RFQ pending for Customer Clarifications', 'No of successful calls made to suppliers', 'No of unanswered calls made to suppliers', 'Unattended calls from supplier', 'Number of expected RFQ', 'Number of Received RFQ'] as $column) {
        expect($html)->toContain($column);
    }

    // Finalized 1 (10 items), pending 1 (8 items), waiting 1, then the calls.
    expect(summaryCells($html, 'data-sourcing-summary', 'Riley Chen'))->toBe(['1', '10', '1', '8', '1', '7', '2', '1'])
        ->and(summaryCells($html, 'data-sourcing-summary', 'Sam Rivera'))->toBe(['0', '0', '1', '8', '0', '3', '—', '—'])
        // Expected, received: received is what they finalized.
        ->and(summaryCells($html, 'data-sourcing-expected', 'Riley Chen'))->toBe(['4', '1'])
        ->and(summaryCells($html, 'data-sourcing-expected', 'Sam Rivera'))->toBe(['—', '0']);

    // RFQ8103 is pending once in the total, though both have a part of it.
    expect($report->viewData('report')['total'])->toMatchArray([
        'finalized' => 1, 'finalized_items' => 10, 'pending' => 1, 'pending_items' => 8, 'customer' => 1,
        'successful_calls' => 10, 'unanswered_calls' => 2, 'unattended_calls' => 1,
    ]);
});

it('is for those who see the performance reports, and on their sidebar and tabs', function () {
    foreach (['Sourcing', 'Data Entry', 'Business Development'] as $role) {
        test()->actingAs(userWithRole($role))->get(summaryUrl())->assertForbidden();
    }

    foreach (['Admin', 'HBDs Operations', 'HR Executive'] as $role) {
        test()->actingAs(userWithRole($role))->get(summaryUrl())->assertOk()
            ->assertSee('href="'.route('admin.reports.sourcing-summary').'"', false);
    }
});

it('lets Senior Operations set a day\'s figures right in the report, a blank clearing one', function () {
    ['riley' => $riley, 'sam' => $sam, 'ops' => $ops] = summaryDay();

    test()->actingAs($ops)->get(summaryUrl())->assertOk()
        ->assertSee('id="sourcing-figures-form"', false)
        ->assertSee('name="figures['.$riley->id.'][expected_rfqs]"', false)
        ->assertSee('name="figures['.$riley->id.'][successful_calls]"', false);

    test()->actingAs($ops)->from(summaryUrl())->put(route('admin.reports.sourcing-summary.update'), [
        'day' => '2026-10-05',
        'figures' => [
            $riley->id => ['expected_rfqs' => '6', 'successful_calls' => '9', 'unanswered_calls' => '', 'unattended_calls' => ''],
            $sam->id => ['expected_rfqs' => '', 'successful_calls' => '', 'unanswered_calls' => '', 'unattended_calls' => ''],
        ],
    ])->assertRedirect(summaryUrl())->assertSessionHas('status', 'Saved the figures for Oct 05, 2026.');

    $saved = SourcingDayFigure::query()->sole();

    expect($saved)
        ->user_id->toBe($riley->id)
        ->expected_rfqs->toBe(6)
        ->successful_calls->toBe(9)
        ->unanswered_calls->toBeNull();

    test()->actingAs($ops)->get(summaryUrl())->assertOk()
        ->assertSee('name="figures['.$riley->id.'][expected_rfqs]" value="6"', false);

    // Saved again, blank: cleared, the row kept to no harm.
    test()->actingAs($ops)->put(route('admin.reports.sourcing-summary.update'), [
        'day' => '2026-10-05',
        'figures' => [$riley->id => ['expected_rfqs' => '', 'successful_calls' => '9']],
    ]);
    expect($saved->refresh()->expected_rfqs)->toBeNull()->and($saved->successful_calls)->toBe(9);
});

it('gives someone without an assigned count a box to type the expected RFQs in', function () {
    ['riley' => $riley, 'sam' => $sam, 'ops' => $ops] = summaryDay();
    SourcingDayFigure::record($sam->id, '2026-10-05', ['expected_rfqs' => 75]);

    test()->actingAs($ops)->get(summaryUrl())->assertOk()
        ->assertSee('<input type="number" form="sourcing-figures-form" name="figures['.$riley->id.'][expected_rfqs]" value=""', false)
        ->assertSee('<input type="number" form="sourcing-figures-form" name="figures['.$sam->id.'][expected_rfqs]" value="75"', false)
        ->assertDontSee('data-expected-assigned', false);

    // Someone who only sees the report gets the figure, not a box.
    test()->actingAs(userWithRole('HR Executive'))->get(summaryUrl())->assertOk()
        ->assertDontSee('name="figures['.$sam->id.'][expected_rfqs]"', false)
        ->assertSee('75');
});

it('refuses figures that make no sense, or for anyone outside Sourcing', function () {
    ['riley' => $riley, 'ops' => $ops] = summaryDay();
    $update = fn (array $data) => test()->actingAs($ops)->from(summaryUrl())->put(route('admin.reports.sourcing-summary.update'), $data);

    $update(['day' => '2026-10-05', 'figures' => [$riley->id => ['expected_rfqs' => '-1']]])->assertSessionHasErrors();
    $update(['day' => '2026-10-05', 'figures' => [$riley->id => ['expected_rfqs' => 'many']]])->assertSessionHasErrors();
    $update(['day' => '2026-10-06', 'figures' => [$riley->id => ['expected_rfqs' => '1']]])->assertSessionHasErrors(['day' => 'Pick today or an earlier day.']);
    $update(['day' => '2026-10-05', 'figures' => [$ops->id => ['expected_rfqs' => '1']]])->assertSessionHasNoErrors();

    expect(SourcingDayFigure::query()->count())->toBe(0);
});

it('lets only Senior Operations and Admin change the report\'s figures — HR Executive only sees them', function () {
    ['riley' => $riley] = summaryDay();
    $hr = userWithRole('HR Executive');
    $data = ['day' => '2026-10-05', 'figures' => [$riley->id => ['expected_rfqs' => '2']]];

    test()->actingAs($hr)->get(summaryUrl())->assertOk()
        ->assertDontSee('id="sourcing-figures-form"', false)
        ->assertDontSee('Save figures');

    foreach ([$hr, $riley, userWithRole('Data Entry')] as $person) {
        test()->actingAs($person)->put(route('admin.reports.sourcing-summary.update'), $data)->assertForbidden();
    }

    expect(SourcingDayFigure::query()->count())->toBe(0);

    test()->actingAs(userWithRole('Admin'))->put(route('admin.reports.sourcing-summary.update'), $data)->assertSessionHasNoErrors();

    expect(SourcingDayFigure::query()->sole()->expected_rfqs)->toBe(2);
});

it('adds the typed-in figures up over a range, where they can\'t be changed', function () {
    ['riley' => $riley, 'ops' => $ops] = summaryDay();
    SourcingDayFigure::factory()->create(['user_id' => $riley->id, 'day' => '2026-10-02', 'successful_calls' => 5, 'unanswered_calls' => 1, 'unattended_calls' => 0, 'expected_rfqs' => 3]);
    SourcingDayFigure::factory()->create(['user_id' => $riley->id, 'day' => '2026-10-05', 'successful_calls' => 7, 'unanswered_calls' => null, 'unattended_calls' => 0, 'expected_rfqs' => 4]);
    // Outside the range.
    SourcingDayFigure::factory()->create(['user_id' => $riley->id, 'day' => '2026-09-30', 'successful_calls' => 100, 'unanswered_calls' => 100, 'unattended_calls' => 100, 'expected_rfqs' => 100]);

    $html = test()->actingAs($ops)->get(summaryUrl(['from' => '2026-10-01', 'to' => '2026-10-05']))->assertOk()
        ->assertDontSee('id="sourcing-figures-form"', false)
        ->assertSee('Pick a single day to change them.')
        ->getContent();

    expect(array_slice(summaryCells($html, 'data-sourcing-summary', e($riley->name)), 5))->toBe(['12', '1', '0'])
        ->and(summaryCells($html, 'data-sourcing-expected', e($riley->name))[0])->toBe('7');
});

it('narrows to the people picked', function () {
    ['riley' => $riley, 'ops' => $ops] = summaryDay();

    test()->actingAs($ops)->get(summaryUrl(['people' => [$riley->id]]))->assertOk()
        ->assertSeeInOrder(['data-sourcing-summary', 'Riley Chen'], false)
        ->assertDontSee('<td class="fw-semibold text-nowrap">Sam Rivera</td>', false);
});

it('leaves out a deactivated account with nothing in the period — not one who did work in it, nor one picked', function () {
    ['riley' => $riley, 'ops' => $ops] = summaryDay();
    $riley->forceFill(['deactivated_at' => now()])->save();
    $gone = tap(userWithRole('Sourcing'), fn (User $person) => $person->forceFill(['name' => 'Morgan Ellis', 'deactivated_at' => now()->subWeek()])->save());
    SourcingExpectedRfq::setFor($gone->id, 5, null);
    $calledIn = tap(userWithRole('Sourcing'), fn (User $person) => $person->forceFill(['name' => 'Jordan Lee', 'deactivated_at' => now()->subWeek()])->save());
    SourcingDayFigure::factory()->create(['user_id' => $calledIn->id, 'day' => '2026-10-05', 'successful_calls' => 2, 'unanswered_calls' => null, 'unattended_calls' => null, 'expected_rfqs' => null]);

    $sheet = test()->actingAs($ops)->get(summaryUrl())->assertOk()
        ->assertDontSee('<td class="fw-semibold text-nowrap">Morgan Ellis</td>', false);

    // Riley finalized and holds RFQs; Jordan's calls were typed in. Morgan's
    // assigned count alone keeps nobody, nor counts in the total.
    expect($sheet->viewData('report')['rows']->pluck('user.name')->all())->toBe(['Jordan Lee', 'Riley Chen', 'Sam Rivera'])
        ->and($sheet->viewData('report')['total'])->toMatchArray(['finalized' => 1, 'successful_calls' => 2, 'expected_rfqs' => null]);

    test()->actingAs($ops)->get(summaryUrl(['people' => [$gone->id]]))->assertOk()
        ->assertSee('<td class="fw-semibold text-nowrap">Morgan Ellis</td>', false);
});

it('counts as received what each person finalized — the same as RFQ Finalized Successfully, on any day or range', function () {
    ['riley' => $riley, 'sam' => $sam, 'ops' => $ops] = summaryDay();

    // Sam finalizes his part of RFQ8103 the next day.
    $shared = Rfq::query()->where('rfq_number', 'RFQ8103')->sole();
    test()->travelTo(CarbonImmutable::parse('2026-10-06 10:00', Setting::DEFAULT_TIMEZONE));
    $shared->completeSourcingPart(2);
    $shared->refresh()->completeDataEntryPart(2, userWithRole('Data Entry'));
    $shared->refresh()->finalizePart(2);

    foreach ([['2026-10-04', '2026-10-04'], ['2026-10-05', '2026-10-05'], ['2026-10-06', '2026-10-06'], ['2026-10-01', '2026-10-06']] as [$from, $to]) {
        $report = test()->actingAs($ops)->get(summaryUrl(['from' => $from, 'to' => $to]))->assertOk()->viewData('report');

        foreach ($report['rows'] as $row) {
            expect($row['received'])->toBe($row['finalized']);
        }
        expect($report['total']['received'])->toBe($report['total']['finalized']);
    }

    expect($report['rows']->firstWhere('user.id', $riley->id)['received'])->toBe(1)
        ->and($report['rows']->firstWhere('user.id', $sam->id)['received'])->toBe(1);
});

it('lets a Sourcing member enter their own calls on their dashboard, today or an earlier day', function () {
    ['riley' => $riley, 'sam' => $sam, 'ops' => $ops] = summaryDay();

    test()->actingAs($riley)->get(route('admin.dashboard'))->assertOk()
        ->assertSee('id="supplier-calls"', false)
        ->assertSee('Your supplier calls')
        ->assertSee('value="2026-10-05"', false)
        ->assertDontSee('expected_rfqs');

    test()->actingAs($riley)->from(route('admin.dashboard'))->patch(route('admin.sourcing-calls.update'), [
        'day' => '2026-10-05', 'successful_calls' => '8', 'unanswered_calls' => '2', 'unattended_calls' => '',
        // Not theirs to set, nor someone else's to enter.
        'expected_rfqs' => '99', 'user_id' => $sam->id,
    ])->assertRedirect(route('admin.dashboard'))->assertSessionHas('status', 'Saved your supplier calls for Oct 05, 2026.');

    $saved = SourcingDayFigure::query()->sole();

    expect($saved)
        ->user_id->toBe($riley->id)
        ->successful_calls->toBe(8)
        ->unanswered_calls->toBe(2)
        ->unattended_calls->toBeNull()
        ->expected_rfqs->toBeNull();

    // It comes back filled in, and in the report.
    test()->actingAs($riley)->get(route('admin.dashboard'))->assertOk()
        ->assertSee('name="successful_calls" id="calls-successful_calls"', false)
        ->assertSee('value="8"', false);
    expect(array_slice(summaryCells(
        test()->actingAs(userWithRole('HR Executive'))->get(summaryUrl())->getContent(), 'data-sourcing-summary', 'Riley Chen'
    ), 5))->toBe(['8', '2', '—']);

    // An earlier day they forgot, reached by picking it.
    test()->actingAs($riley)->get(route('admin.dashboard', ['calls_date' => '2026-10-02']))->assertOk()
        ->assertSee('name="day" value="2026-10-02"', false);
    test()->actingAs($riley)->patch(route('admin.sourcing-calls.update'), ['day' => '2026-10-02', 'successful_calls' => '1'])->assertSessionHasNoErrors();
    expect(SourcingDayFigure::query()->where('day', '2026-10-02')->sole()->successful_calls)->toBe(1);

    // A later day isn't offered, nor taken.
    test()->actingAs($riley)->get(route('admin.dashboard', ['calls_date' => '2026-10-09']))->assertOk()
        ->assertSee('name="day" value="2026-10-05"', false);
    test()->actingAs($riley)->patch(route('admin.sourcing-calls.update'), ['day' => '2026-10-06', 'successful_calls' => '1'])
        ->assertSessionHasErrorsIn('sourcingCalls', ['day' => 'Pick today or an earlier day.']);
    test()->actingAs($riley)->patch(route('admin.sourcing-calls.update'), ['day' => '2026-10-05', 'successful_calls' => '-3'])
        ->assertSessionHasErrorsIn('sourcingCalls', ['successful_calls' => 'A count can\'t be less than 0.']);

    // Their saves leave what Senior Operations set; only Sourcing has calls of their own.
    $saved->update(['expected_rfqs' => 5]);
    test()->actingAs($riley)->patch(route('admin.sourcing-calls.update'), ['day' => '2026-10-05', 'successful_calls' => '9']);
    expect($saved->refresh())->expected_rfqs->toBe(5)->successful_calls->toBe(9);

    test()->actingAs($ops)->patch(route('admin.sourcing-calls.update'), ['day' => '2026-10-05', 'successful_calls' => '1'])->assertForbidden();
});

it('writes nothing for a member who saves blanks, and nothing when nothing changed', function () {
    ['riley' => $riley] = summaryDay();

    test()->actingAs($riley)->patch(route('admin.sourcing-calls.update'), ['day' => '2026-10-05', 'successful_calls' => '', 'unanswered_calls' => '', 'unattended_calls' => ''])->assertSessionHasNoErrors();

    expect(DB::table('sourcing_day_figures')->count())->toBe(0);

    SourcingDayFigure::record($riley->id, '2026-10-05', ['successful_calls' => 4]);
    $updatedAt = SourcingDayFigure::query()->sole()->updated_at;

    test()->travel(5)->minutes();
    SourcingDayFigure::record($riley->id, '2026-10-05', ['successful_calls' => 4]);

    expect(SourcingDayFigure::query()->sole()->updated_at->equalTo($updatedAt))->toBeTrue();
});

it('lists the Sourcing Summary one line a day, latest first, added up, with View — and Delete for Senior Operations and Admin', function () {
    ['riley' => $riley, 'sam' => $sam, 'ops' => $ops] = summaryDay();
    SourcingDayFigure::factory()->create(['user_id' => $riley->id, 'day' => '2026-10-05', 'successful_calls' => 7, 'unanswered_calls' => 2, 'unattended_calls' => null, 'expected_rfqs' => 4]);
    SourcingDayFigure::factory()->create(['user_id' => $sam->id, 'day' => '2026-10-05', 'successful_calls' => 3, 'unanswered_calls' => null, 'unattended_calls' => null, 'expected_rfqs' => 1]);
    SourcingDayFigure::factory()->create(['user_id' => $riley->id, 'day' => '2026-10-02', 'successful_calls' => 5, 'unanswered_calls' => 1, 'unattended_calls' => 0, 'expected_rfqs' => null]);

    $page = test()->actingAs($ops)->get(route('admin.reports.sourcing-summary'))->assertOk();
    $html = $page->getContent();
    $line = fn (string $day) => array_slice(array_map(
        fn (string $cell) => trim(strip_tags($cell)),
        preg_match_all('/<td[^>]*>(.*?)<\/td>/s', Str::betweenFirst($html, 'data-day="'.$day.'"', '</tr>'), $cells) ? $cells[1] : [],
    ), 1, 6);

    expect($page->viewData('days')->pluck('day')->all())->toBe(['2026-10-05', '2026-10-02'])
        // People, the calls, expected, and received: the 1 RFQ finalized that Monday, as the day's sheet totals it.
        ->and($line('2026-10-05'))->toBe(['2', '10', '2', '—', '5', '1'])
        ->and($line('2026-10-02'))->toBe(['1', '5', '1', '0', '—', '0'])
        ->and($html)->toContain('href="'.e(summaryUrl(['from' => '2026-10-05', 'to' => '2026-10-05'])).'"')
        ->toContain('action="'.route('admin.reports.sourcing-summary.destroy', '2026-10-05').'"')
        ->toContain('Add or open a day');

    // HR Executive sees it, and can't delete.
    test()->actingAs(userWithRole('HR Executive'))->get(route('admin.reports.sourcing-summary'))->assertOk()
        ->assertSee('data-day="2026-10-05"', false)
        ->assertDontSee(route('admin.reports.sourcing-summary.destroy', '2026-10-05'), false);

    // Nobody else does.
    test()->actingAs($riley)->get(route('admin.reports.sourcing-summary'))->assertForbidden();
});

it('lets Senior Operations and Admin delete a day\'s typed-in figures, that day\'s alone, leaving what the RFQs say', function () {
    ['riley' => $riley, 'sam' => $sam, 'ops' => $ops] = summaryDay();
    $list = route('admin.reports.sourcing-summary');
    SourcingDayFigure::factory()->create(['user_id' => $riley->id, 'day' => '2026-10-05']);
    SourcingDayFigure::factory()->create(['user_id' => $sam->id, 'day' => '2026-10-05']);
    SourcingDayFigure::factory()->create(['user_id' => $riley->id, 'day' => '2026-10-02']);
    $finalizedBefore = DB::table('rfq_user')->whereNotNull('finalized_at')->count();

    foreach ([userWithRole('HR Executive'), $riley, userWithRole('Data Entry')] as $person) {
        test()->actingAs($person)->delete(route('admin.reports.sourcing-summary.destroy', '2026-10-05'))->assertForbidden();
    }
    expect(SourcingDayFigure::query()->count())->toBe(3);

    test()->actingAs($ops)->from($list)->delete(route('admin.reports.sourcing-summary.destroy', '2026-10-05'))
        ->assertRedirect($list)
        ->assertSessionHas('status', 'Deleted the typed-in figures for Oct 05, 2026.');

    expect(SourcingDayFigure::query()->pluck('day')->all())->toBe(['2026-10-02'])
        ->and(DB::table('rfq_user')->whereNotNull('finalized_at')->count())->toBe($finalizedBefore);

    // Its sheet still opens, worked out from the RFQs.
    $html = test()->actingAs($ops)->get(summaryUrl(['from' => '2026-10-05', 'to' => '2026-10-05']))->assertOk()->getContent();
    expect(array_slice(summaryCells($html, 'data-sourcing-summary', 'Riley Chen'), 0, 5))->toBe(['1', '10', '1', '8', '1']);

    test()->actingAs(userWithRole('Admin'))->delete(route('admin.reports.sourcing-summary.destroy', '2026-10-02'))->assertSessionHasNoErrors();
    expect(SourcingDayFigure::query()->count())->toBe(0);

    test()->actingAs($ops)->delete('/admin/reports/sourcing-summary/not-a-day')->assertNotFound();
});

it('drops a day from the list once its figures are all cleared', function () {
    ['riley' => $riley, 'ops' => $ops] = summaryDay();
    SourcingDayFigure::record($riley->id, '2026-10-05', ['expected_rfqs' => 3]);

    test()->actingAs($ops)->put(route('admin.reports.sourcing-summary.update'), [
        'day' => '2026-10-05',
        'figures' => [$riley->id => ['expected_rfqs' => '', 'successful_calls' => '', 'unanswered_calls' => '', 'unattended_calls' => '']],
    ])->assertSessionHasNoErrors();

    expect(SourcingDayFigure::query()->count())->toBe(0);
});

it('gives a Sourcing member their Daily Summary: their own days, each to view or delete', function () {
    ['riley' => $riley, 'sam' => $sam, 'ops' => $ops] = summaryDay();
    $page = route('admin.sourcing-calls.index');
    SourcingDayFigure::factory()->create(['user_id' => $riley->id, 'day' => '2026-10-05', 'successful_calls' => 7, 'unanswered_calls' => 2, 'unattended_calls' => null, 'expected_rfqs' => 4]);
    SourcingDayFigure::factory()->create(['user_id' => $riley->id, 'day' => '2026-10-02', 'successful_calls' => 5, 'unanswered_calls' => 1, 'unattended_calls' => 0, 'expected_rfqs' => null]);
    SourcingDayFigure::factory()->create(['user_id' => $sam->id, 'day' => '2026-10-01', 'successful_calls' => 9]);

    $list = test()->actingAs($riley)->get($page)->assertOk()
        ->assertSee('<span class="nav-link-label">Daily Summary</span>', false)
        ->assertSee('id="supplier-calls"', false)
        ->assertSee('action="'.route('admin.sourcing-calls.destroy', '2026-10-05').'"', false);

    // Theirs alone, latest first — and today's worked-out figures with what's expected.
    expect($list->viewData('days')->pluck('day')->all())->toBe(['2026-10-05', '2026-10-02'])
        ->and($list->viewData('summary'))->toMatchArray(['finalized' => 1, 'finalized_items' => 10, 'pending' => 1, 'pending_items' => 8, 'customer' => 1, 'received' => 1, 'expected_rfqs' => 4]);

    // View: that day, loaded to update.
    $earlier = test()->actingAs($riley)->get(route('admin.sourcing-calls.index', ['calls_date' => '2026-10-02']))->assertOk()
        ->assertSee('name="day" value="2026-10-02"', false)
        ->assertSee('value="5"', false);
    expect($earlier->viewData('summary')['finalized'])->toBe(0);

    // Updating it stays on the one line.
    test()->actingAs($riley)->from($page)->patch(route('admin.sourcing-calls.update'), ['day' => '2026-10-02', 'successful_calls' => '6'])->assertRedirect($page);
    expect(SourcingDayFigure::query()->where('user_id', $riley->id)->where('day', '2026-10-02')->sole()->successful_calls)->toBe(6);

    // Delete: their calls go; what Senior Operations expected stays, with nothing left to delete.
    test()->actingAs($riley)->from($page)->delete(route('admin.sourcing-calls.destroy', '2026-10-05'))
        ->assertRedirect($page)
        ->assertSessionHas('status', 'Deleted your supplier calls for Oct 05, 2026.');
    expect(SourcingDayFigure::query()->where('user_id', $riley->id)->where('day', '2026-10-05')->sole())
        ->successful_calls->toBeNull()
        ->unanswered_calls->toBeNull()
        ->expected_rfqs->toBe(4);
    test()->actingAs($riley)->get($page)->assertDontSee('action="'.route('admin.sourcing-calls.destroy', '2026-10-05').'"', false);

    // With nothing expected, the day goes altogether — and never someone else's.
    test()->actingAs($riley)->delete(route('admin.sourcing-calls.destroy', '2026-10-02'));
    test()->actingAs($riley)->delete(route('admin.sourcing-calls.destroy', '2026-10-01'));
    expect(SourcingDayFigure::query()->where('day', '2026-10-02')->exists())->toBeFalse()
        ->and(SourcingDayFigure::query()->where('user_id', $sam->id)->sole()->successful_calls)->toBe(9);

    // Only Sourcing has one.
    test()->actingAs($ops)->get($page)->assertForbidden();
    test()->actingAs($ops)->delete(route('admin.sourcing-calls.destroy', '2026-10-05'))->assertForbidden();
});

it('links from the dashboard card to all their days, without leaving the card behind', function () {
    ['riley' => $riley] = summaryDay();

    test()->actingAs($riley)->get(route('admin.dashboard'))->assertOk()
        ->assertSee('id="supplier-calls"', false)
        ->assertSee('href="'.route('admin.sourcing-calls.index').'" class="small fw-semibold"', false);
});

/**
 * The popup listing the RFQs behind one of the sheet's figures ($show), on
 * 5 October, for whoever $query says.
 *
 * @param  array<string, mixed>  $query
 */
function summaryRfqs(User $viewer, string $show, array $query = []): TestResponse
{
    return test()->actingAs($viewer)->get(route('admin.reports.sourcing-summary.rfqs', ['show' => $show, 'from' => '2026-10-05', 'to' => '2026-10-05'] + $query));
}

it('makes each RFQ figure on the sheet open the RFQs behind it — a 0 has none to open', function () {
    ['riley' => $riley, 'sam' => $sam] = summaryDay();

    $html = test()->actingAs(userWithRole('HR Executive'))->get(summaryUrl())->assertOk()->getContent();
    $rowOf = fn (string $name) => Str::betweenFirst(Str::after($html, 'data-sourcing-summary'), '<td class="fw-semibold text-nowrap">'.$name.'</td>', '</tr>');
    $opens = fn (string $show, ?User $user) => 'data-summary-rfqs="'.e(route('admin.reports.sourcing-summary.rfqs', ['show' => $show, 'from' => '2026-10-05', 'to' => '2026-10-05'] + ($user ? ['user' => $user->id] : ['people' => []]))).'"';

    foreach (['finalized', 'finalized_items', 'pending', 'pending_items', 'customer'] as $show) {
        expect($rowOf('Riley Chen'))->toContain($opens($show, $riley))
            ->and($html)->toContain($opens($show, null));
    }

    // Sam finalized nothing and has nothing waiting for the customer.
    expect($rowOf('Sam Rivera'))->toContain($opens('pending', $sam))->toContain($opens('pending_items', $sam))
        ->not->toContain($opens('finalized', $sam))->not->toContain($opens('finalized_items', $sam))->not->toContain($opens('customer', $sam))
        ->and($html)->toContain('id="summaryRfqsModal"');
});

it('lists a person\'s RFQs behind each figure, with when and their status now, adding up to the figure', function () {
    ['riley' => $riley] = summaryDay();
    $hr = userWithRole('HR Executive');

    $finalized = summaryRfqs($hr, 'finalized', ['user' => $riley->id])->assertOk();
    expect($finalized->viewData('rfqs'))->toMatchArray(['rfqs' => 1, 'items' => 10])
        ->and($finalized->viewData('rfqs')['rows']->pluck('rfq.rfq_number')->all())->toBe(['RFQ8101']);
    $finalized->assertSeeInOrder(['RFQ Finalized Successfully', 'Riley Chen', 'Finalized on 05-10-2026', 'RFQ8101', 'Oct 05, 2026 4:00 PM', 'In Senior Operations review']);

    // The items figure: the same RFQs, their items added up.
    summaryRfqs($hr, 'finalized_items', ['user' => $riley->id])->assertOk()
        ->assertSeeInOrder(['data-breakdown-title="Total items in Finalized RFQ"', 'Riley Chen', '<div class="summary-rfqs-figure ">', '1', '<div class="summary-rfqs-figure is-clicked">', '10', 'RFQ8101'], false);

    $pending = summaryRfqs($hr, 'pending', ['user' => $riley->id])->assertOk();
    expect($pending->viewData('rfqs'))->toMatchArray(['rfqs' => 1, 'items' => 8]);
    $pending->assertSeeInOrder(['No of Pending RFQ', 'Still with Riley Chen now', 'Part', 'Received', 'RFQ8103', 'P1 of P2', 'Oct 05, 2026 4:00 PM', 'In progress']);

    summaryRfqs($hr, 'customer', ['user' => $riley->id])->assertOk()
        ->assertSeeInOrder(['RFQ pending for Customer Clarifications', 'RFQ8102', 'On Hold · waiting for customer']);
});

it('counts every RFQ or part on hold as pending for the customer, not as pending, until it\'s resumed', function () {
    ['riley' => $riley, 'sam' => $sam, 'ops' => $ops] = summaryDay();
    $hr = userWithRole('HR Executive');
    $shared = Rfq::query()->where('rfq_number', 'RFQ8103')->sole();
    $figures = fn () => test()->actingAs($hr)->get(summaryUrl())->assertOk()->viewData('report');

    // One part held, without saying it's for the customer: only its holder's moves.
    $shared->changePartStatus(2, Rfq::ON_HOLD, $ops, 'Paused');
    $rows = $figures()['rows']->keyBy(fn (array $row) => $row['user']->name);
    expect($rows['Sam Rivera'])->toMatchArray(['pending' => 0, 'pending_items' => 0, 'customer' => 1])
        ->and($rows['Riley Chen'])->toMatchArray(['pending' => 1, 'pending_items' => 8, 'customer' => 1]);
    $shared->refresh()->changePartStatus(2, 'Pending', $ops);

    // The whole RFQ held.
    $shared->refresh()->changeStatus(Rfq::ON_HOLD, $ops, 'Paused');
    expect($figures()['total'])->toMatchArray(['pending' => 0, 'pending_items' => 0, 'customer' => 2]);
    expect(summaryRfqs($hr, 'customer', ['user' => $riley->id])->assertOk()->viewData('rfqs')['rows']->pluck('rfq.rfq_number')->all())->toBe(['RFQ8102', 'RFQ8103'])
        ->and(summaryRfqs($hr, 'pending', ['user' => $sam->id])->assertOk()->viewData('rfqs')['rfqs'])->toBe(0);

    $shared->refresh()->changeStatus('Pending', $ops);
    expect($figures()['total'])->toMatchArray(['pending' => 1, 'pending_items' => 8, 'customer' => 1]);
});

it('lists everyone\'s RFQs for the Total, each RFQ once with each part\'s holder', function () {
    summaryDay();

    $pending = summaryRfqs(userWithRole('HR Executive'), 'pending')->assertOk();
    $rows = $pending->viewData('rfqs')['rows'];

    expect($pending->viewData('rfqs'))->toMatchArray(['rfqs' => 1, 'items' => 8])
        ->and($rows->sole()['parts']->map(fn (array $part) => [$part['part'], $part['person']->name])->all())->toBe([[1, 'Riley Chen'], [2, 'Sam Rivera']]);
    $pending->assertSeeInOrder(['Everyone picked', 'Sourcing', 'RFQ8103', 'Riley Chen', 'P1 of P2', 'Sam Rivera', 'P2 of P2']);
});

it('lists RFQs adding up to each figure on the sheet, over a range too', function () {
    ['riley' => $riley] = summaryDay();
    $hr = userWithRole('HR Executive');
    test()->travelTo(CarbonImmutable::parse('2026-10-07 11:00', Setting::DEFAULT_TIMEZONE));
    Rfq::query()->where('rfq_number', 'RFQ8103')->sole()->completeSourcingPart(1);

    foreach ([['2026-10-05', '2026-10-05'], ['2026-10-01', '2026-10-07']] as [$from, $to]) {
        $report = test()->actingAs($hr)->get(summaryUrl(['from' => $from, 'to' => $to]))->assertOk()->viewData('report');
        $popup = fn (string $show, array $query) => test()->actingAs($hr)->get(route('admin.reports.sourcing-summary.rfqs', ['show' => $show, 'from' => $from, 'to' => $to] + $query))->assertOk()->viewData('rfqs');

        foreach ([...$report['rows']->map(fn (array $row) => [$row, ['user' => $row['user']->id]]), [$report['total'], []]] as [$figures, $query]) {
            expect($popup('finalized', $query))->toMatchArray(['rfqs' => $figures['finalized'], 'items' => $figures['finalized_items']])
                ->and($popup('pending', $query))->toMatchArray(['rfqs' => $figures['pending'], 'items' => $figures['pending_items']])
                ->and($popup('customer', $query)['rfqs'])->toBe($figures['customer']);
        }
    }

    // Riley's part went to Data Entry on the 7th: still pending with them, now with Data Entry.
    summaryRfqs($hr, 'pending', ['user' => $riley->id, 'to' => '2026-10-07'])->assertOk()->assertSee('With Data Entry');
});

it('opens the RFQs only for those who see the reports, and only for a figure and someone in Sourcing', function () {
    ['riley' => $riley, 'ops' => $ops] = summaryDay();

    summaryRfqs($riley, 'finalized', ['user' => $riley->id])->assertForbidden();
    summaryRfqs($ops, 'finalized', ['user' => $riley->id])->assertOk();

    summaryRfqs($ops, 'received', ['user' => $riley->id])->assertNotFound();
    summaryRfqs($ops, 'finalized', ['user' => $ops->id])->assertNotFound();
    summaryRfqs($ops, 'finalized', ['user' => 999999])->assertNotFound();
});

it('links each RFQ to its page only for those who can open RFQs', function () {
    ['riley' => $riley] = summaryDay();
    $link = 'href="'.e(Rfq::query()->where('rfq_number', 'RFQ8101')->sole()->detailsUrl(1)).'"';

    $hr = userWithRole('HR Executive');
    summaryRfqs($hr, 'finalized', ['user' => $riley->id])->assertSee($link, false);

    // userWithRole() gives the role rfqs.view, so it's taken away after.
    Role::findByName('HR Executive')->revokePermissionTo('rfqs.view');
    summaryRfqs($hr->fresh(), 'finalized', ['user' => $riley->id])->assertOk()->assertDontSee($link, false)->assertSee('RFQ8101');
});
