<?php

use App\Models\PrivateMessage;
use App\Models\Rfq;
use App\Models\RfqComment;
use App\Models\RfqReturn;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    foreach ([...Rfq::WORKFLOW_ROLES, 'Admin'] as $role) {
        Role::findOrCreate($role);
    }
});

/**
 * RFQ1001, split between the given Sourcing members, every part sent to
 * finalize by $enteredBy in Data Entry.
 *
 * @param  array<int, User>  $holders
 */
function enteredRfq(array $holders, User $enteredBy): Rfq
{
    $rfq = splitAmong(Rfq::factory()->create(['rfq_number' => 'RFQ1001', 'subject' => 'Replace exit signs']), $holders);

    foreach (array_keys($holders) as $part) {
        $rfq->refresh()->completeSourcingPart($part);
        startDataEntryOn($rfq, $part, $enteredBy);
        $rfq->refresh()->completeDataEntryPart($part, $enteredBy, 'Done', 12);
    }

    return $rfq->refresh();
}

/**
 * @param  array<string, mixed>  $payload
 */
function rejectsToDataEntry(User $user, Rfq $rfq, array $payload): TestResponse
{
    return test()->actingAs($user)->patch(route('admin.rfqs.reject-data-entry', $rfq), $payload);
}

/**
 * What's on $user's page of their RFQs ($view null: their queue), its lists alone.
 */
function dataEntryPage(User $user, ?string $view = null): string
{
    return pageMain(test()->actingAs($user)->get(route('admin.rfqs.index', array_filter(['status' => 'Pending', 'view' => $view])))->assertOk());
}

it('puts Reject beside Return and Finalize wherever Sourcing can finalize, only once Data Entry has sent it', function () {
    $riley = userWithRole('Sourcing');
    $rfq = splitAmong(Rfq::factory()->create(), [1 => $riley]);
    $button = 'data-action="'.route('admin.rfqs.reject-data-entry', $rfq).'"';

    $rfq->completeSourcingPart(1);
    test()->actingAs($riley)->get(route('admin.rfqs.index', ['status' => 'Pending']))->assertOk()->assertDontSee($button, false);

    $rfq->refresh()->completeDataEntryPart(1, userWithRole('Data Entry'));

    foreach ([route('admin.rfqs.index', ['status' => 'Pending']), route('admin.rfqs.show', $rfq), route('admin.dashboard')] as $page) {
        test()->actingAs($riley)->get($page)->assertOk()
            ->assertSee($button, false)
            ->assertSee('data-kind="reject_data_entry"', false)
            ->assertSee('data-action="'.route('admin.rfqs.return-data-entry', $rfq).'"', false)
            ->assertSee('action="'.route('admin.rfqs.finalize', $rfq).'"', false);
    }
});

it('sends the part to Data Entry\'s Rejected page with the reason, and tells whoever entered it', function () {
    $riley = userWithRole('Sourcing');
    $morgan = userWithRole('Data Entry');
    $rfq = enteredRfq([1 => $riley], $morgan);

    rejectsToDataEntry($riley, $rfq, ['part' => 1, 'reason' => 'Unit prices are in the wrong currency'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'Rejected RFQ1001 to Data Entry.');

    $part = $rfq->refresh()->assigneeForPart(1)->pivot;
    expect($part->data_entry_completed_at)->toBeNull()
        ->and($part->data_entry_started_at)->toBeNull()
        ->and($part->completed_at)->not->toBeNull()
        ->and($part->isRejectedBySourcing())->toBeTrue()
        ->and($rfq->data_entry_completed_at)->toBeNull()
        ->and($rfq->partAwaitsFinalize(1))->toBeFalse()
        ->and(Rfq::dataEntryRejectedCount($morgan->id))->toBe(1)
        ->and(Rfq::queueCounts())->toMatchArray(['data_entry' => 0, 'data_entry_returns' => 0, 'data_entry_rejected' => 1]);

    // On their Rejected page, to start on again — and only there.
    expect(dataEntryPage($morgan, 'rejected'))
        ->toContain('Rejected by Sourcing (finalize): Unit prices are in the wrong currency')
        ->toContain('action="'.route('admin.rfqs.start-data-entry', $rfq).'"')
        ->not->toContain('Send back to')
        ->and(Str::before(dataEntryPage($morgan), 'id="rfq-de-completed"'))->not->toContain('RFQ1001')
        ->and(dataEntryPage($morgan, 'returns'))->not->toContain('RFQ1001');

    // The sidebar's count, and their dashboard, lead there.
    test()->actingAs($morgan)->get(route('admin.dashboard'))->assertOk()
        ->assertSee('title="1 rejected back by Sourcing or a reviewer"', false)
        ->assertSee('1 part was rejected back to Data Entry')
        ->assertDontSee('sent back to Data Entry');

    expect(PrivateMessage::query()->where('recipient_id', $morgan->id)->latest('id')->value('body'))
        ->toContain('Rejected RFQ1001 to you in Data Entry')
        ->toContain('Unit prices are in the wrong currency');
});

it('reads as a rejection on the thread, the progress chart and the line items history', function () {
    $riley = userWithRole('Sourcing');
    $rfq = enteredRfq([1 => $riley], userWithRole('Data Entry'));
    rejectsToDataEntry($riley, $rfq, ['part' => 1, 'reason' => 'Two lines are duplicated']);

    $comment = RfqComment::query()->where('action', 'returned_to_data_entry')->sole();
    expect($comment->actionLabel())->toBe('Rejected to Data Entry')
        ->and($comment->user_id)->toBe($riley->id)
        ->and($comment->body)->toBe('Two lines are duplicated')
        ->and(collect($rfq->refresh()->lineItemsHistory(1))->pluck('title')->all())->toContain('Rejected to Data Entry');

    test()->actingAs($riley)->get(route('admin.rfqs.show', $rfq))->assertOk()
        ->assertSee('Rejected to Data Entry')
        ->assertSee('Rejected by Sourcing');
});

it('keeps the rejection for good: who entered it, who rejected it and why', function () {
    $riley = userWithRole('Sourcing');
    $morgan = userWithRole('Data Entry');
    $rfq = enteredRfq([1 => $riley], $morgan);
    rejectsToDataEntry($riley, $rfq, ['part' => 1, 'reason' => 'Wrong quantities']);

    // Put right, sent on and its comment deleted, the record stands.
    startDataEntryOn($rfq, 1, $morgan);
    $rfq->refresh()->completeDataEntryPart(1, $morgan, 'Fixed', 12);
    RfqComment::query()->delete();

    $record = RfqReturn::query()->sole();
    expect($record)
        ->from_stage->toBe('finalize')
        ->target_stage->toBe('data_entry')
        ->is_return->toBeFalse()
        ->reason->toBe('Wrong quantities')
        ->returned_by->toBe($riley->id)
        ->and((int) $record->part_before['data_entry_completed_by'])->toBe($morgan->id)
        ->and((int) $record->part_before['data_entry_entries'])->toBe(12);
});

it('comes back to Sourcing to finalize once corrected, and can be rejected again', function () {
    $riley = userWithRole('Sourcing');
    $morgan = userWithRole('Data Entry');
    $rfq = enteredRfq([1 => $riley], $morgan);

    foreach (['Wrong currency', 'Still wrong'] as $reason) {
        rejectsToDataEntry($riley, $rfq->refresh(), ['part' => 1, 'reason' => $reason])->assertSessionHasNoErrors();
        startDataEntryOn($rfq, 1, $morgan);
        test()->actingAs($morgan)->patch(route('admin.rfqs.complete-data-entry', $rfq), ['entries' => 12, 'part' => 1, 'comment' => 'Fixed'])->assertSessionHasNoErrors();

        expect($rfq->refresh()->partAwaitsFinalize(1))->toBeTrue()
            ->and($rfq->assigneeForPart(1)->pivot->isRejectedBySourcing())->toBeFalse()
            ->and(dataEntryPage($morgan, 'rejected'))->not->toContain('RFQ1001');
    }

    expect(RfqReturn::query()->orderBy('id')->pluck('reason')->all())->toBe(['Wrong currency', 'Still wrong']);

    test()->actingAs($riley)->patch(route('admin.rfqs.finalize', $rfq), ['part' => 1, 'submitted_line_items' => [1 => 12]])->assertSessionHasNoErrors();
    expect($rfq->refresh()->stage)->toBe('senior_ops_review');
});

it('doesn\'t record a Return as an error, nor keep it as rejected', function () {
    $riley = userWithRole('Sourcing');
    $morgan = userWithRole('Data Entry');
    $rfq = enteredRfq([1 => $riley], $morgan);
    rejectsToDataEntry($riley, $rfq, ['part' => 1, 'reason' => 'Wrong currency']);
    startDataEntryOn($rfq, 1, $morgan);
    $rfq->refresh()->completeDataEntryPart(1, $morgan, 'Fixed', 12);

    test()->actingAs($riley)->patch(route('admin.rfqs.return-data-entry', $rfq), ['part' => 1, 'reason' => 'The customer added a line'])
        ->assertSessionHas('status', 'Sent RFQ1001 back to Data Entry.');

    expect(RfqReturn::query()->count())->toBe(1)
        ->and($rfq->refresh()->assigneeForPart(1)->pivot->isRejectedTo('data_entry'))->toBeFalse()
        ->and(Str::before(dataEntryPage($morgan), 'id="rfq-de-completed"'))->toContain('Returned by Sourcing: The customer added a line')
        ->and(dataEntryPage($morgan, 'rejected'))->not->toContain('RFQ1001');
});

it('goes back to Sourcing, not straight to a reviewer who had sent the part to Data Entry before', function () {
    $riley = userWithRole('Sourcing');
    $morgan = userWithRole('Data Entry');
    $head = userWithRole('Head of Business Development');
    $rfq = enteredRfq([1 => $riley], $morgan);
    $rfq->finalizePart(1);
    $rfq->refresh()->approveSeniorOpsPart(1, userWithRole('HBDs Operations'));
    $rfq->refresh()->rejectPartToStage(1, 'data_entry', 'Totals are off', $head);
    expect($rfq->refresh()->openReturnFor(1))->not->toBeNull()
        ->and(RfqReturn::query()->sole()->reason)->toBe('Totals are off');

    startDataEntryOn($rfq, 1, $morgan);
    $rfq->refresh()->completeDataEntryPart(1, $morgan, 'Fixed', 12);
    rejectsToDataEntry($riley, $rfq->refresh(), ['part' => 1, 'reason' => 'Still off']);

    expect($rfq->refresh()->openReturnFor(1))->toBeNull();
});

it('only rejects the one part on a split', function () {
    [$riley, $sam] = [userWithRole('Sourcing'), userWithRole('Sourcing')];
    $rfq = enteredRfq([1 => $riley, 2 => $sam], userWithRole('Data Entry'));

    rejectsToDataEntry($sam, $rfq, ['part' => 2, 'reason' => 'Missing the delivery charge'])->assertSessionHasNoErrors();

    expect($rfq->refresh()->partAwaitsFinalize(1))->toBeTrue()
        ->and($rfq->partAwaitsFinalize(2))->toBeFalse()
        ->and(RfqReturn::query()->sole()->part_number)->toBe(2);
});

it('asks for a reason, changing nothing without one', function () {
    $riley = userWithRole('Sourcing');
    $rfq = enteredRfq([1 => $riley], userWithRole('Data Entry'));

    rejectsToDataEntry($riley, $rfq, ['part' => 1, 'reason' => ' '])
        ->assertSessionHas('error', 'Add a reason to reject this part to Data Entry.');

    expect($rfq->refresh()->partAwaitsFinalize(1))->toBeTrue()
        ->and(RfqReturn::query()->count())->toBe(0);
});

it('lets only the part\'s own member, or Admin as them, reject it', function () {
    [$riley, $sam] = [userWithRole('Sourcing'), userWithRole('Sourcing')];
    $rfq = enteredRfq([1 => $riley, 2 => $sam], userWithRole('Data Entry'));

    foreach ([$sam, userWithRole('Data Entry'), userWithRole('HBDs Operations')] as $someoneElse) {
        rejectsToDataEntry($someoneElse, $rfq, ['part' => 1, 'reason' => 'Not mine'])->assertForbidden();
    }

    expect(RfqReturn::query()->count())->toBe(0);

    rejectsToDataEntry(userWithRole('Admin'), $rfq, ['part' => 1, 'reason' => 'For Riley', 'acting_user_id' => $riley->id])->assertSessionHasNoErrors();
    expect(RfqReturn::query()->sole()->returned_by)->toBe($riley->id);
});

it('refuses a part that isn\'t waiting to be finalized, and records one sent twice only once', function () {
    $riley = userWithRole('Sourcing');
    $rfq = enteredRfq([1 => $riley], userWithRole('Data Entry'));
    $alsoOpen = Rfq::query()->find($rfq->id)->load('assignees');

    rejectsToDataEntry($riley, $rfq, ['part' => 1, 'reason' => 'Wrong currency'])->assertSessionHasNoErrors();
    rejectsToDataEntry($riley, $rfq, ['part' => 1, 'reason' => 'Wrong currency'])->assertStatus(422);

    // The same moment: read before the first went through.
    $alsoOpen->returnToDataEntry(1, 'Wrong currency', asReject: true);

    expect(RfqReturn::query()->count())->toBe(1)
        ->and(RfqComment::query()->where('action', 'returned_to_data_entry')->count())->toBe(1);
});
