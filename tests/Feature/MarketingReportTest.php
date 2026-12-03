<?php

use App\Models\Rfq;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Role;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    foreach ([...Rfq::WORKFLOW_ROLES, 'Admin', 'HR Executive'] as $role) {
        Role::findOrCreate($role);
    }

    test()->travelTo(CarbonImmutable::parse('2026-12-04 12:00', Setting::DEFAULT_TIMEZONE));
});

/**
 * Someone in Business Development called $name.
 */
function marketer(string $name): User
{
    return tap(userWithRole('Business Development'))->update(['name' => $name]);
}

/**
 * An RFQ $creator made at $at ("Y-m-d H:i" in Colombo), now $status.
 */
function rfqCreatedBy(User $creator, string $at, string $status = 'Pending', int $items = 1): Rfq
{
    return Rfq::factory()->create([
        'created_by' => $creator->id,
        'created_at' => CarbonImmutable::parse($at, Setting::DEFAULT_TIMEZONE)->utc(),
        'status' => $status,
        'number_of_items' => $items,
    ]);
}

/**
 * The Marketing report's rows as Admin sees them, by name, and its total.
 *
 * @param  array<string, mixed>  $query
 * @return array{rows: Collection<string, array<string, mixed>>, total: array<string, mixed>, names: array<int, string>}
 */
function marketingReport(array $query = []): array
{
    $report = test()->actingAs(userWithRole('Admin'))->get(route('admin.reports.marketing', $query))->assertOk()->viewData('report');

    return [
        'rows' => $report['rows']->keyBy(fn (array $row) => $row['user']->name)->map(fn (array $row) => collect($row)->except('user')->all()),
        'total' => $report['total'],
        'names' => $report['rows']->map(fn (array $row) => $row['user']->name)->all(),
    ];
}

it('counts each business developer\'s RFQs created this month, and how many are completed, open and cancelled', function () {
    $ayesha = marketer('Ayesha Silva');
    marketer('Bimal Fernando');
    rfqCreatedBy($ayesha, '2026-12-01 09:00', 'Completed', 10);
    rfqCreatedBy($ayesha, '2026-12-02 10:00', 'Pending', 5);
    rfqCreatedBy($ayesha, '2026-12-03 11:00', Rfq::ON_HOLD, 2);
    rfqCreatedBy($ayesha, '2026-12-04 08:00', Rfq::CANCELLED, 1);
    // Last month's, and an Admin's, aren't counted.
    rfqCreatedBy($ayesha, '2026-11-30 23:59', 'Completed');
    rfqCreatedBy(userWithRole('Admin'), '2026-12-02 10:00', 'Completed');

    ['rows' => $rows, 'total' => $total] = marketingReport();

    expect($rows['Ayesha Silva'])->toBe(['total' => 4, 'completed' => 1, 'open' => 2, 'cancelled' => 1, 'rate' => 25.0, 'items' => 18])
        ->and($rows['Bimal Fernando'])->toBe(['total' => 0, 'completed' => 0, 'open' => 0, 'cancelled' => 0, 'rate' => 0.0, 'items' => 0])
        ->and($total)->toBe(['total' => 4, 'completed' => 1, 'open' => 2, 'cancelled' => 1, 'rate' => 25.0, 'items' => 18]);
});

it('takes any range of dates, by the day each RFQ was created in Colombo', function () {
    $ayesha = marketer('Ayesha Silva');
    rfqCreatedBy($ayesha, '2026-06-15 09:00', 'Completed');
    rfqCreatedBy($ayesha, '2026-11-30 23:59', 'Completed');
    rfqCreatedBy($ayesha, '2026-12-01 00:01');

    expect(marketingReport(['from' => '2026-01-01', 'to' => '2026-12-04'])['rows']['Ayesha Silva'])
        ->toMatchArray(['total' => 3, 'completed' => 2, 'open' => 1, 'rate' => 66.67])
        ->and(marketingReport(['from' => '2026-11-30', 'to' => '2026-11-30'])['rows']['Ayesha Silva'])
        ->toMatchArray(['total' => 1, 'completed' => 1]);
});

it('sorts by name, RFQ count or completed RFQs, and narrows to the people picked', function () {
    $ayesha = marketer('Ayesha Silva');
    $bimal = marketer('Bimal Fernando');
    $chamari = marketer('Chamari Perera');
    rfqCreatedBy($bimal, '2026-12-01 09:00', 'Completed');
    rfqCreatedBy($bimal, '2026-12-01 10:00', 'Completed');
    foreach (['09:00', '10:00', '11:00'] as $time) {
        rfqCreatedBy($chamari, "2026-12-02 {$time}");
    }
    rfqCreatedBy($ayesha, '2026-12-03 09:00', 'Completed');

    expect(marketingReport()['names'])->toBe(['Ayesha Silva', 'Bimal Fernando', 'Chamari Perera'])
        ->and(marketingReport(['sort' => 'rfqs', 'dir' => 'desc'])['names'])->toBe(['Chamari Perera', 'Bimal Fernando', 'Ayesha Silva'])
        ->and(marketingReport(['sort' => 'completed', 'dir' => 'desc'])['names'])->toBe(['Bimal Fernando', 'Ayesha Silva', 'Chamari Perera'])
        ->and(marketingReport(['people' => [$ayesha->id, $chamari->id]])['names'])->toBe(['Ayesha Silva', 'Chamari Perera']);
});

it('leaves out someone deactivated who created nothing in the range, unless they\'re picked', function () {
    marketer('Ayesha Silva');
    $gone = marketer('Dinesh Kumar');
    $gone->forceFill(['deactivated_at' => now()->subMonth()])->save();

    expect(marketingReport()['names'])->toBe(['Ayesha Silva'])
        ->and(marketingReport(['people' => [$gone->id]])['names'])->toBe(['Dinesh Kumar']);
});

it('shows the table with its total, for those who see the performance reports, from their sidebar', function () {
    $ayesha = marketer('Ayesha Silva');
    rfqCreatedBy($ayesha, '2026-12-01 09:00', 'Completed');

    test()->actingAs(userWithRole('Admin'))->get(route('admin.reports.marketing'))->assertOk()
        ->assertSeeInOrder(['Business developer', 'Total RFQs created', 'Completed RFQs', 'Ayesha Silva', '1', '1', '100.00%', 'Total']);

    test()->actingAs(userWithRole('Sourcing'))->get(route('admin.reports.marketing'))->assertForbidden();
    test()->actingAs(userWithRole('Business Development'))->get(route('admin.reports.marketing'))->assertForbidden();
    test()->actingAs(userWithRole('HR Executive'))->get(route('admin.reports.marketing'))->assertOk();
    test()->actingAs(userWithRole('HBDs Operations'))->get(route('admin.dashboard'))->assertSee(route('admin.reports.marketing'));
    test()->actingAs(userWithRole('Admin'))->get(route('admin.dashboard'))->assertSee(route('admin.reports.marketing'));
});
