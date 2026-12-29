<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Rfq;
use App\Models\RfqRequest;
use App\Models\Setting;
use App\Notifications\RfqRequestAnswered;
use App\Notifications\RfqRequestSubmitted;
use App\PerformanceReports;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Requests for more RFQs, since 2026-12-29 at the user's request. A Sourcing
 * member (rfq-requests.create) sees how many RFQs have come in through the
 * system, and asks HBDs Operations for more when they haven't enough;
 * HBDs Operations and Admin (rfq-requests.respond) see the requests, review
 * each against the member's workload, and approve or decline it — and the
 * member is told in their bell (RfqRequestAnswered). See App\Models\RfqRequest.
 */
class RfqRequestController extends Controller
{
    /**
     * How many answered requests a page lists.
     */
    public const PER_PAGE = 20;

    /**
     * The RFQ Requests page: what's come in through the system; for a
     * Sourcing member, their request waiting (or the form to ask) and their
     * requests; for those who answer, the requests waiting, each with the
     * member's workload, and the ones answered.
     */
    public function index(Request $request): View
    {
        $user = $request->user();
        $asks = $user->canAskForRfqs();
        $answers = $user->canAnswerRfqRequests();

        abort_unless($asks || $answers, 403, 'Your role doesn\'t ask for or answer requests for more RFQs.');

        $today = Setting::today();
        $reports = new PerformanceReports;
        $waiting = $answers
            ? RfqRequest::query()->waiting()->with('user')->oldest()->get()
            : collect();

        return view('admin.rfq_requests.index', [
            'asks' => $asks,
            'answers' => $answers,
            'figures' => Rfq::receivedFigures(),
            'yourWaiting' => $asks ? RfqRequest::waitingFrom($user) : null,
            'yourPending' => $asks ? Rfq::sourcingPendingCount($user->id) : 0,
            'yourReceived' => $asks ? [
                'today' => $reports->receivedRfqCount($user, $today, $today),
                'month' => $reports->receivedRfqCount($user, substr($today, 0, 8).'01', $today),
            ] : null,
            'yourRequests' => $asks
                ? RfqRequest::query()->where('user_id', $user->id)->with('respondedBy')->latest('id')->paginate(self::PER_PAGE, pageName: 'yours')->withQueryString()
                : null,
            'waiting' => $waiting,
            // Each asker's workload now, beside what it was when they asked.
            'pendingNow' => $waiting->pluck('user_id')->unique()->mapWithKeys(fn (int $id) => [$id => Rfq::sourcingPendingCount($id)])->all(),
            'answered' => $answers
                ? RfqRequest::query()->where('status', '!=', RfqRequest::PENDING)->with(['user', 'respondedBy'])->latest('updated_at')->latest('id')->paginate(self::PER_PAGE, pageName: 'answered')->withQueryString()
                : null,
        ]);
    }

    /**
     * A Sourcing member asks for more RFQs — one request waiting at a time —
     * and those who answer are told (RfqRequestSubmitted).
     */
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->canAskForRfqs(), 403, 'Your role doesn\'t ask for more RFQs.');

        $validated = $request->validateWithBag('rfqRequest', [
            'rfq_count' => ['required', 'integer', 'min:1', 'max:'.RfqRequest::MAX_RFQS],
            'reason' => ['nullable', 'string', 'max:'.RfqRequest::MAX_TEXT],
        ], [
            'rfq_count.required' => 'Say how many RFQs you need.',
            'rfq_count.*' => 'Ask for 1 to '.RfqRequest::MAX_RFQS.' RFQs.',
            'reason.max' => 'Keep the reason to '.number_format(RfqRequest::MAX_TEXT).' characters.',
        ]);

        if (RfqRequest::waitingFrom($user) !== null) {
            return back()->with('error', 'You already have a request waiting for an answer. Withdraw it first to ask again.');
        }

        $rfqRequest = RfqRequest::create([
            'user_id' => $user->id,
            'rfq_count' => (int) $validated['rfq_count'],
            'reason' => filled($validated['reason'] ?? null) ? trim($validated['reason']) : null,
            'pending_when_asked' => Rfq::sourcingPendingCount($user->id),
            'status' => RfqRequest::PENDING,
        ]);

        Notification::send(RfqRequestSubmitted::recipients($user), new RfqRequestSubmitted($rfqRequest->setRelation('user', $user)));

        return back()->with('status', 'Sent your request for '.trans_choice('1 more RFQ|:count more RFQs', $rfqRequest->rfq_count, ['count' => $rfqRequest->rfq_count]).' to HBDs Operations. You\'ll be told here and in your notifications when they answer.');
    }

    /**
     * A Sourcing member withdraws their own request while it's waiting.
     */
    public function withdraw(Request $request, RfqRequest $rfqRequest): RedirectResponse
    {
        abort_unless($rfqRequest->user_id === $request->user()->id, 403, 'Only the person who asked can withdraw a request.');

        if (! $rfqRequest->isWaiting()) {
            return back()->with('error', 'That request has already been '.strtolower($rfqRequest->statusLabel()).'.');
        }

        $rfqRequest->update(['status' => RfqRequest::WITHDRAWN]);
        $this->settleAlerts($rfqRequest);

        return back()->with('status', 'Withdrew your request for '.trans_choice('1 more RFQ|:count more RFQs', $rfqRequest->rfq_count, ['count' => $rfqRequest->rfq_count]).'.');
    }

    /**
     * HBDs Operations (or Admin) approve a waiting request, for how many
     * RFQs, or decline it, saying why; the member is told
     * (RfqRequestAnswered).
     */
    public function respond(Request $request, RfqRequest $rfqRequest): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->canAnswerRfqRequests(), 403, 'Your role doesn\'t answer requests for more RFQs.');

        if (! $rfqRequest->isWaiting()) {
            return back()->with('error', 'That request has already been '.strtolower($rfqRequest->statusLabel()).'.');
        }

        $validated = $request->validateWithBag('rfqResponse', [
            'decision' => ['required', Rule::in(['approve', 'decline'])],
            'approved_count' => ['exclude_unless:decision,approve', 'required', 'integer', 'min:1', 'max:'.RfqRequest::MAX_RFQS],
            'response' => ['nullable', 'required_if:decision,decline', 'string', 'max:'.RfqRequest::MAX_TEXT],
        ], [
            'decision.*' => 'Choose Approve or Decline.',
            'approved_count.required' => 'Say how many RFQs you\'ll assign.',
            'approved_count.*' => 'Approve 1 to '.RfqRequest::MAX_RFQS.' RFQs.',
            'response.required_if' => 'Say why you\'re declining it.',
            'response.max' => 'Keep the message to '.number_format(RfqRequest::MAX_TEXT).' characters.',
        ]);

        $approved = $validated['decision'] === 'approve';

        $rfqRequest->update([
            'status' => $approved ? RfqRequest::APPROVED : RfqRequest::DECLINED,
            'approved_count' => $approved ? (int) $validated['approved_count'] : null,
            'response' => filled($validated['response'] ?? null) ? trim($validated['response']) : null,
            'responded_by' => $user->id,
            'responded_at' => now(),
        ]);
        $this->settleAlerts($rfqRequest);

        $asker = $rfqRequest->user;

        if ($asker !== null && ! $asker->isDeactivated()) {
            $asker->notify(new RfqRequestAnswered($rfqRequest->setRelation('respondedBy', $user)));
        }

        return back()->with('status', ($approved ? 'Approved' : 'Declined')." {$asker?->name}'s request. They've been told.");
    }

    /**
     * Once a request is answered or withdrawn, nobody else needs to be asked
     * to answer it: its alerts still unread (RfqRequestSubmitted) are marked
     * read, so they leave everyone's bell count.
     */
    private function settleAlerts(RfqRequest $rfqRequest): void
    {
        DatabaseNotification::query()
            ->where('type', RfqRequestSubmitted::class)
            ->where('data->rfq_request_id', $rfqRequest->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }
}
