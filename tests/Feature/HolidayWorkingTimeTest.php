<?php

use App\Models\ExtraWorkingHour;
use App\Models\Rfq;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Spatie\Permission\Models\Role;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    foreach (Rfq::WORKFLOW_ROLES as $role) {
        Role::findOrCreate($role);
    }
});

/**
 * A moment in Colombo — the working hours' own time zone; 2026-10-05 is a
 * Monday: 08:30–17:00, lunch 12:30–13:30.
 */
function holidayClock(string $time): CarbonImmutable
{
    return CarbonImmutable::parse($time, Setting::DEFAULT_TIMEZONE);
}

it('counts no working time on a company holiday', function () {
    Setting::putHolidays(['2026-10-06' => 'National Day']);

    // Monday counts in full; Tuesday, the holiday, not at all.
    expect(Setting::workingSecondsBetween(holidayClock('2026-10-05 00:00'), holidayClock('2026-10-07 00:00')))->toBe(27000)
        ->and(Setting::workingSecondsBetween(holidayClock('2026-10-06 00:00'), holidayClock('2026-10-07 00:00')))->toBe(0)
        ->and(Setting::isWorkingTime(holidayClock('2026-10-06 10:00')))->toBeFalse()
        ->and(Setting::isWorkingTime(holidayClock('2026-10-07 10:00')))->toBeTrue();
});

it('counts no one\'s extra hours on a holiday', function () {
    $riley = userWithRole('Sourcing');
    ExtraWorkingHour::factory()->create(['user_id' => $riley->id, 'start' => '19:00', 'end' => '20:00', 'starts_on' => '2026-10-01']);
    Setting::putHolidays(['2026-10-06' => '']);

    expect(Setting::workingSecondsBetween(holidayClock('2026-10-06 00:00'), holidayClock('2026-10-07 00:00'), $riley->id))->toBe(0)
        ->and(Setting::workingSecondsBetween(holidayClock('2026-10-07 18:00'), holidayClock('2026-10-07 21:00'), $riley->id))->toBe(3600);
});

it('says a holiday is why time isn\'t counting, and when it counts again', function () {
    Setting::putHolidays(['2026-10-06' => 'National Day', '2026-10-07' => '']);

    expect(Setting::offHoursReason(holidayClock('2026-10-06 10:00')))
        ->toBe('Tuesday is a holiday (National Day). Time counts again on Thursday at 08:30.')
        ->and(Setting::offHoursReason(holidayClock('2026-10-05 17:30')))
        ->toBe('Working hours are over for today — they ended at 17:00. Time counts again on Thursday at 08:30.');
});
