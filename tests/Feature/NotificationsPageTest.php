<?php

use App\Models\PrivateMessage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;

uses(LazilyRefreshDatabase::class);

/**
 * $count alerts for $user, "Alert 1" the oldest, a minute apart.
 */
function alertsFor(User $user, int $count): void
{
    $start = CarbonImmutable::parse('2026-12-01 08:00');

    foreach (range(1, $count) as $number) {
        $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'App\Notifications\DataEntryIdle',
            'data' => ['message' => "Alert {$number}", 'note' => 'open it', 'icon' => 'bi-bell'],
            'created_at' => $start->addMinutes($number),
        ]);
    }
}

/**
 * The lines' texts on the full list, as $user sees it.
 *
 * @param  array<string, mixed>  $query
 * @return array<int, string>
 */
function notificationLines(User $user, array $query = []): array
{
    $html = test()->actingAs($user)->get(route('admin.notifications.index', $query))->assertOk()->getContent();
    preg_match_all('/<span class="notification-item-text">([^<]*)<\/span>/', Str::between($html, 'id="live-main"', '</main>'), $texts);

    return $texts[1];
}

it('ends the bell\'s menu with Show more, which opens everything on a page of its own', function () {
    $riley = userWithRole('Sourcing');
    alertsFor($riley, 10);

    $bell = Str::between(test()->actingAs($riley)->get(route('admin.dashboard'))->assertOk()->getContent(), 'id="notificationBell"', '</header>');

    expect(preg_match_all('/class="notification-item(?: [^"]*)?"/', $bell))->toBe(8)
        ->and($bell)->toContain('href="'.route('admin.notifications.index').'" class="notification-menu-foot"')
        ->and(notificationLines($riley))->toBe(array_map(fn (int $n) => "Alert {$n}", range(10, 1)));
});

it('lists the messages with the alerts, newest first, and only their own', function () {
    $riley = userWithRole('Sourcing');
    $sam = tap(userWithRole('Data Entry'))->update(['name' => 'Sam Rivera']);
    alertsFor($riley, 2);
    alertsFor($sam, 3);
    test()->travelTo(CarbonImmutable::parse('2026-12-02 09:00'));
    PrivateMessage::query()->create(['sender_id' => $sam->id, 'recipient_id' => $riley->id, 'body' => 'Can you check RFQ1858?']);

    expect(notificationLines($riley))->toBe(['Sam Rivera: Can you check RFQ1858?', 'Alert 2', 'Alert 1']);
});

it('shows fifty at a time, Show more adding fifty, and marks nothing read by being looked at', function () {
    $riley = userWithRole('Sourcing');
    alertsFor($riley, 60);

    test()->actingAs($riley)->get(route('admin.notifications.index'))->assertOk()
        ->assertSee('60 unread')
        ->assertSee('href="'.route('admin.notifications.index', ['show' => 100]).'"', false);

    expect(notificationLines($riley))->toHaveCount(50)
        ->and(notificationLines($riley)[49])->toBe('Alert 11')
        ->and(notificationLines($riley, ['show' => 100]))->toHaveCount(60)
        ->and($riley->unreadNotifications()->count())->toBe(60);

    // The list's own Show more, below it — the bell keeps its own.
    expect(pageMain(test()->actingAs($riley)->get(route('admin.notifications.index', ['show' => 100]))))->not->toContain('Show more')
        ->and(pageMain(test()->actingAs($riley)->get(route('admin.notifications.index'))))->toContain('Show more');
});

it('says when there\'s nothing yet, with no Show more in the bell', function () {
    $riley = userWithRole('Sourcing');

    test()->actingAs($riley)->get(route('admin.notifications.index'))->assertOk()
        ->assertSee('No alerts or messages yet.')
        ->assertDontSee('notification-menu-foot');
});
