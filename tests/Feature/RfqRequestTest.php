<?php

use App\Models\Rfq;
use App\Models\RfqRequest;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\RfqRequestAnswered;
use App\Notifications\RfqRequestSubmitted;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    foreach ([...Rfq::WORKFLOW_ROLES, 'Admin', 'HR Executive', 'Operation Assistant Trainee'] as $role) {
        Role::findOrCreate($role);
    }

    test()->travelTo(CarbonImmutable::parse('2026-12-29 10:00', Setting::DEFAULT_TIMEZONE));
});

function requestStaff(string $role, string $name): User
{
    return tap(userWithRole($role))->update(['name' => $name]);
}

/**
 * RFQs created at $at ("Y-m-d H:i" in Colombo), by $creator if given.
 */
function rfqsCreatedAt(string $at, int $count = 1, ?User $creator = null): void
{
    Rfq::factory()->count($count)->create([
        'created_at' => CarbonImmutable::parse($at, Setting::DEFAULT_TIMEZONE),
        'created_by' => $creator?->id,
    ]);
}

it('shows Sourcing only the RFQs that reached them, and sends their request to those who answer', function () {
    Notification::fake();
    $riley = requestStaff('Sourcing', 'Riley Chen');
    $ops = requestStaff('HBDs Operations', 'Nimal Silva');
    $trainee = requestStaff('Operation Assistant Trainee', 'Tara Perera');
    $admin = requestStaff('Admin', 'Ada Admin');
    $sam = requestStaff('Sourcing', 'Sam Rivera');

    rfqsCreatedAt('2026-12-29 08:45', 2);
    rfqsCreatedAt('2026-12-03 09:00');
    rfqsCreatedAt('2026-11-20 09:00');
    // Given to Riley in November and today, to Sam today: no longer waiting to be assigned.
    test()->travelTo(CarbonImmutable::parse('2026-11-20 09:30', Setting::DEFAULT_TIMEZONE));
    splitAmong(Rfq::factory()->create(['created_at' => now()]), [1 => $riley]);
    test()->travelTo(CarbonImmutable::parse('2026-12-29 09:00', Setting::DEFAULT_TIMEZONE));
    splitAmong(Rfq::factory()->create(['created_at' => now()]), [1 => $riley]);
    splitAmong(Rfq::factory()->create(['created_at' => now()]), [1 => $sam]);
    test()->travelTo(CarbonImmutable::parse('2026-12-29 10:00', Setting::DEFAULT_TIMEZONE));

    // Riley sees only their own: not the whole system's, nor Sam's.
    $page = test()->actingAs($riley)->get(route('admin.rfq-requests.index'))->assertOk();
    expect($page->viewData('figures'))->toBeNull()
        ->and($page->viewData('yourReceived'))->toBe(['today' => 1, 'month' => 1, 'total' => 2])
        ->and($page->viewData('yourPending'))->toBe(2);
    $page->assertSeeText("RFQs you've received")
        ->assertSeeInOrder(['Received today', 'Received this month', 'Total received', 'Parts to work on now'])
        ->assertDontSee('RFQs received through the system')
        ->assertDontSee('Waiting to be assigned to Sourcing')
        ->assertSee('Send request');

    test()->actingAs($riley)->get(route('admin.dashboard'))->assertOk()
        ->assertSeeText("RFQs you've received")
        ->assertDontSee('RFQs received through the system')
        ->assertDontSee('Waiting to be assigned to Sourcing')
        ->assertViewHas('yourReceived', ['today' => 1, 'month' => 1, 'total' => 2]);

    // Those who answer see the whole system's.
    $opsPage = test()->actingAs($ops)->get(route('admin.rfq-requests.index'))->assertOk()
        ->assertSee('RFQs received through the system')
        ->assertSee('Waiting to be assigned to Sourcing');
    expect($opsPage->viewData('figures'))->toBe(['today' => 4, 'month' => 5, 'total' => 7, 'waiting' => 4])
        ->and($opsPage->viewData('yourReceived'))->toBeNull();

    test()->actingAs($riley)->post(route('admin.rfq-requests.store'), ['rfq_count' => 3, 'reason' => 'I have finished everything assigned to me.'])
        ->assertRedirect()->assertSessionHas('status');

    $request = RfqRequest::sole();
    expect([$request->user_id, $request->rfq_count, $request->reason, $request->pending_when_asked, $request->status])
        ->toBe([$riley->id, 3, 'I have finished everything assigned to me.', 2, RfqRequest::PENDING]);

    Notification::assertSentTo([$ops, $trainee], RfqRequestSubmitted::class, function (RfqRequestSubmitted $alert, array $channels, User $notifiable) use ($request) {
        $data = $alert->toArray($notifiable);

        return $alert->request->is($request)
            && $data['message'] === 'Riley Chen asked for 3 more RFQs: I have finished everything assigned to me.'
            && str_ends_with($data['url'], '#rfq-request-'.$request->id);
    });
    // Admin can answer, but isn't sent it unless it's switched on for them; Sourcing can't answer.
    Notification::assertNotSentTo([$admin, $sam, $riley], RfqRequestSubmitted::class);

    // One waiting at a time.
    test()->actingAs($riley)->post(route('admin.rfq-requests.store'), ['rfq_count' => 1])->assertSessionHas('error');
    expect(RfqRequest::count())->toBe(1);

    test()->actingAs($riley)->get(route('admin.rfq-requests.index'))->assertOk()
        ->assertSee('Your request for 3 more RFQs is waiting for an answer.')
        ->assertDontSee('Send request');
});

it('refuses a request without a number, or with too many', function () {
    $riley = requestStaff('Sourcing', 'Riley Chen');

    foreach ([['rfq_count' => ''], ['rfq_count' => 0], ['rfq_count' => RfqRequest::MAX_RFQS + 1], ['rfq_count' => 2, 'reason' => str_repeat('a', RfqRequest::MAX_TEXT + 1)]] as $asked) {
        test()->actingAs($riley)->post(route('admin.rfq-requests.store'), $asked)->assertSessionHasErrorsIn('rfqRequest');
    }

    expect(RfqRequest::count())->toBe(0);
});

it('lets HBDs Operations approve a request, tells the member, and takes it out of everyone\'s bell', function () {
    $riley = requestStaff('Sourcing', 'Riley Chen');
    $ops = requestStaff('HBDs Operations', 'Nimal Silva');
    $trainee = requestStaff('Operation Assistant Trainee', 'Tara Perera');

    test()->actingAs($riley)->post(route('admin.rfq-requests.store'), ['rfq_count' => 3, 'reason' => 'All done.']);
    $request = RfqRequest::sole();
    expect($trainee->unreadNotifications()->count())->toBe(1);

    test()->actingAs($ops)->get(route('admin.rfq-requests.index'))->assertOk()
        ->assertSeeInOrder(['Waiting for an answer', 'Riley Chen', 'asked for', '3 more RFQs', 'All done.', 'Approve', 'Decline']);

    test()->actingAs($ops)->patch(route('admin.rfq-requests.respond', $request), ['decision' => 'approve', 'approved_count' => 2, 'response' => 'Two are on the way.'])
        ->assertRedirect()->assertSessionHas('status');

    $request->refresh();
    expect([$request->status, $request->approved_count, $request->response, $request->responded_by])
        ->toBe([RfqRequest::APPROVED, 2, 'Two are on the way.', $ops->id])
        ->and($request->responded_at)->not->toBeNull()
        // Nobody else is asked to answer it any more.
        ->and($trainee->unreadNotifications()->count())->toBe(0);

    $answer = $riley->notifications()->where('type', RfqRequestAnswered::class)->sole();
    expect($answer->data['message'])->toBe('Nimal Silva approved your request for 3 more RFQs: 2 RFQs will be assigned to you — Two are on the way.')
        ->and($answer->data['icon'])->toBe('bi-check2-circle');

    // The member sees the answer on their page and dashboard.
    test()->actingAs($riley)->get(route('admin.rfq-requests.index'))->assertOk()
        ->assertSeeInOrder(['Your requests', '3 RFQs', 'All done.', 'Approved', '2 RFQs will be assigned to you', 'Two are on the way.', 'Nimal Silva']);
    test()->actingAs($riley)->get(route('admin.dashboard'))->assertOk()
        ->assertSee('approved your request for 3 more RFQs: 2 RFQs will be assigned to you.');

    // It can't be answered twice.
    test()->actingAs($trainee)->patch(route('admin.rfq-requests.respond', $request), ['decision' => 'decline', 'response' => 'No.'])->assertSessionHas('error');
    expect($request->fresh()->status)->toBe(RfqRequest::APPROVED);
});

it('needs a reason to decline, and tells the member why', function () {
    $riley = requestStaff('Sourcing', 'Riley Chen');
    $trainee = requestStaff('Operation Assistant Trainee', 'Tara Perera');
    $request = RfqRequest::factory()->for($riley)->create(['rfq_count' => 2]);

    test()->actingAs($trainee)->patch(route('admin.rfq-requests.respond', $request), ['decision' => 'decline', 'rfq_request_id' => $request->id])
        ->assertSessionHasErrorsIn('rfqResponse', ['response']);
    test()->actingAs($trainee)->patch(route('admin.rfq-requests.respond', $request), ['decision' => 'approve', 'approved_count' => 0])
        ->assertSessionHasErrorsIn('rfqResponse', ['approved_count']);
    test()->actingAs($trainee)->patch(route('admin.rfq-requests.respond', $request), ['decision' => 'maybe'])
        ->assertSessionHasErrorsIn('rfqResponse', ['decision']);
    expect($request->fresh()->status)->toBe(RfqRequest::PENDING);

    test()->actingAs($trainee)->patch(route('admin.rfq-requests.respond', $request), ['decision' => 'decline', 'approved_count' => 5, 'response' => 'Nothing new has come in yet.'])
        ->assertSessionHasNoErrors();

    $request->refresh();
    expect([$request->status, $request->approved_count, $request->response])->toBe([RfqRequest::DECLINED, null, 'Nothing new has come in yet.'])
        ->and($riley->notifications()->sole()->data['message'])->toBe('Tara Perera declined your request for 2 more RFQs — Nothing new has come in yet.');
});

it('lets a member withdraw their own waiting request, and ask again', function () {
    $riley = requestStaff('Sourcing', 'Riley Chen');
    $sam = requestStaff('Sourcing', 'Sam Rivera');
    $ops = requestStaff('HBDs Operations', 'Nimal Silva');

    test()->actingAs($riley)->post(route('admin.rfq-requests.store'), ['rfq_count' => 2]);
    $request = RfqRequest::sole();

    test()->actingAs($sam)->patch(route('admin.rfq-requests.withdraw', $request))->assertForbidden();
    test()->actingAs($riley)->patch(route('admin.rfq-requests.withdraw', $request))->assertSessionHas('status');

    expect($request->fresh()->status)->toBe(RfqRequest::WITHDRAWN)
        ->and($ops->unreadNotifications()->count())->toBe(0);

    // Withdrawn, it can't be answered — and they can ask again.
    test()->actingAs($ops)->patch(route('admin.rfq-requests.respond', $request), ['decision' => 'approve', 'approved_count' => 2])->assertSessionHas('error');
    test()->actingAs($riley)->post(route('admin.rfq-requests.store'), ['rfq_count' => 1])->assertSessionHas('status');
    expect(RfqRequest::count())->toBe(2);

    test()->actingAs($ops)->get(route('admin.rfq-requests.index'))->assertOk()
        ->assertSeeInOrder(['Answered', 'Riley Chen', 'Withdrawn']);
});

it('keeps asking to those with rfq-requests.create and answering to those with rfq-requests.respond', function () {
    $riley = requestStaff('Sourcing', 'Riley Chen');
    $ops = requestStaff('HBDs Operations', 'Nimal Silva');
    $dataEntry = requestStaff('Data Entry', 'Dee Entry');
    $admin = requestStaff('Admin', 'Ada Admin');
    $request = RfqRequest::factory()->for($riley)->create();

    test()->actingAs($dataEntry)->get(route('admin.rfq-requests.index'))->assertForbidden();
    test()->actingAs($dataEntry)->post(route('admin.rfq-requests.store'), ['rfq_count' => 1])->assertForbidden();
    test()->actingAs($riley)->patch(route('admin.rfq-requests.respond', $request), ['decision' => 'approve', 'approved_count' => 1])->assertForbidden();
    test()->actingAs($ops)->post(route('admin.rfq-requests.store'), ['rfq_count' => 1])->assertForbidden();

    // Admin answers, without being asked to.
    test()->actingAs($admin)->get(route('admin.rfq-requests.index'))->assertOk()->assertSee('Waiting for an answer')->assertDontSee('Send request');
    test()->actingAs($admin)->patch(route('admin.rfq-requests.respond', $request), ['decision' => 'approve', 'approved_count' => 1])->assertSessionHas('status');

    // Switched off on the Roles page, the page goes too.
    Role::findByName('Sourcing')->revokePermissionTo('rfq-requests.create');
    test()->actingAs($riley->fresh())->get(route('admin.rfq-requests.index'))->assertForbidden();
});

it('puts RFQ Requests in the sidebar, with the requests waiting for those who answer', function () {
    $riley = requestStaff('Sourcing', 'Riley Chen');
    $ops = requestStaff('HBDs Operations', 'Nimal Silva');
    $admin = requestStaff('Admin', 'Ada Admin');

    test()->actingAs($riley)->get(route('admin.dashboard'))->assertOk()
        ->assertSee(route('admin.rfq-requests.index'), false)
        ->assertSee('Daily RFQ Report')
        ->assertSee('Ask for more RFQs');

    RfqRequest::factory()->for($riley)->create();
    RfqRequest::factory()->create(['user_id' => requestStaff('Sourcing', 'Sam Rivera')->id]);

    test()->actingAs($riley)->get(route('admin.dashboard'))->assertOk()
        ->assertSee('Your request is waiting for an answer', false)
        ->assertDontSee('data-ask-more', false);
    test()->actingAs($ops)->get(route('admin.dashboard'))->assertOk()
        ->assertSee('2 waiting for an answer')
        ->assertSee('2 requests for more RFQs from Sourcing are waiting for your answer.');
    test()->actingAs($admin)->get(route('admin.dashboard'))->assertOk()
        ->assertSee('2 from Sourcing, waiting for an answer');
});

it('shows Business Development how many RFQs they have sent HBDs Operations', function () {
    $bd = requestStaff('Business Development', 'Bea Dev');
    $other = requestStaff('Business Development', 'Bo Other');

    rfqsCreatedAt('2026-12-29 08:45', 2, $bd);
    rfqsCreatedAt('2026-12-10 09:00', 1, $bd);
    rfqsCreatedAt('2026-10-10 09:00', 1, $bd);
    rfqsCreatedAt('2026-12-29 09:00', 3, $other);
    test()->travelTo(CarbonImmutable::parse('2026-12-29 09:30', Setting::DEFAULT_TIMEZONE));
    splitAmong(Rfq::query()->where('created_by', $bd->id)->oldest('id')->first(), [1 => requestStaff('Sourcing', 'Riley Chen')]);

    $page = test()->actingAs($bd)->get(route('admin.dashboard'))->assertOk();

    expect($page->viewData('submissions'))->toBe(['today' => 2, 'month' => 3, 'total' => 4, 'waiting' => 3]);
    $page->assertSeeInOrder(['RFQ Submission Summary', 'RFQs sent to HBDs Operations', 'Sent today', 'Sent this month', 'Total sent', 'Waiting to be assigned to Sourcing']);
});

it('lists the request alert on Settings → Notifications, for HBDs Operations to begin with', function () {
    expect(Setting::alertRolesFor(RfqRequestSubmitted::ALERT))->toEqualCanonicalizing(['hbds-operations', 'operation-assistant-trainee']);

    test()->actingAs(requestStaff('Admin', 'Ada Admin'))->get(route('admin.settings.edit'))->assertOk()
        ->assertSee('Sourcing asked for more RFQs');
});
