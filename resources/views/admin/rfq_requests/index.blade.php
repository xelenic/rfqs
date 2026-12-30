{{--
    The RFQ Requests page (Admin\RfqRequestController::index()). First, for
    those who answer, how many RFQs have come in through the system; a
    Sourcing member (rfq-requests.create) sees only their own: how many
    reached them and their parts to work on now. Then, for the member: their
    request waiting (to withdraw) or the form to ask for more, and their requests with the
    answers. For those who answer (rfq-requests.respond): the requests
    waiting, oldest first, each with the member's workload then and now and
    a form to approve (for how many) or decline (saying why); then the ones
    answered or withdrawn.

    Expects: $asks, $answers, $figures, $yourWaiting, $yourPending,
    $yourReceived, $yourRequests, $waiting, $pendingNow, $answered.
--}}
@extends('layouts.app')

@section('title', 'RFQ Requests')

@php
    $rfqs = fn (int $count) => trans_choice('1 RFQ|:count RFQs', $count, ['count' => number_format($count)]);
    $at = fn ($time) => $time?->toBusinessTimezone()->format('M d, Y g:i A') ?? '—';
    $unassignedUrl = $answers && auth()->user()->can('rfqs.view')
        ? route('admin.rfqs.index', ['status' => 'Pending'] + (auth()->user()->hasRole('Admin') ? ['role' => 'hbds-operations'] : []))
        : null;
@endphp

@section('content')
    @if ($answers)
        <div class="card mb-4" data-rfqs-received>
            <div class="card-header"><i class="bi bi-inboxes"></i> RFQs received through the system</div>
            <div class="card-body">
                @include('admin.dashboard._received_tiles', ['figures' => $figures, 'waitingUrl' => $unassignedUrl])

                @if ($asks)
                    <p class="small text-muted-soft mt-3 mb-0" data-your-received>
                        Assigned to you: <strong>{{ $rfqs($yourReceived['today']) }}</strong> today · <strong>{{ $rfqs($yourReceived['month']) }}</strong> this month.
                        You have <strong>{{ trans_choice('1 part|:count parts', $yourPending, ['count' => $yourPending]) }}</strong> to work on now.
                    </p>
                @endif
            </div>
        </div>
    @else
        <div class="card mb-4" data-rfqs-received="mine">
            <div class="card-header"><i class="bi bi-inboxes"></i> RFQs you've received</div>
            <div class="card-body">
                @include('admin.dashboard._received_tiles', [
                    'figures' => $yourReceived + ['pending' => $yourPending],
                    'mine' => true,
                    'pendingUrl' => route('admin.rfqs.index', ['status' => 'Pending']),
                ])
            </div>
        </div>
    @endif

    @if ($asks)
        <div class="card mb-4" id="ask">
            <div class="card-header"><i class="bi bi-plus-circle"></i> Ask HBDs Operations for more RFQs</div>
            @if ($yourWaiting)
                <div class="card-body d-flex flex-wrap align-items-start justify-content-between gap-3" data-your-waiting-request>
                    <div>
                        <div class="fw-semibold">Your request for {{ trans_choice('1 more RFQ|:count more RFQs', $yourWaiting->rfq_count, ['count' => $yourWaiting->rfq_count]) }} is waiting for an answer.</div>
                        <div class="small text-muted-soft">Sent {{ $at($yourWaiting->created_at) }}. You'll get a notification when HBDs Operations answer.</div>
                        @if ($yourWaiting->reason)
                            <div class="small mt-1 rfq-request-reason">{{ $yourWaiting->reason }}</div>
                        @endif
                    </div>
                    <form method="POST" action="{{ route('admin.rfq-requests.withdraw', $yourWaiting) }}"
                          data-confirm="Withdraw your request for {{ trans_choice('1 more RFQ|:count more RFQs', $yourWaiting->rfq_count, ['count' => $yourWaiting->rfq_count]) }}?" data-confirm-title="Withdraw request" data-confirm-ok="Withdraw">
                        @csrf
                        @method('PATCH')
                        <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="bi bi-x-circle"></i> Withdraw</button>
                    </form>
                </div>
            @else
                <form method="POST" action="{{ route('admin.rfq-requests.store') }}" class="card-body" data-ask-form>
                    @csrf
                    <div class="row g-3">
                        <div class="col-sm-4 col-lg-2">
                            <label for="rfq-count" class="form-label small">How many RFQs</label>
                            <input type="number" name="rfq_count" id="rfq-count" min="1" max="{{ \App\Models\RfqRequest::MAX_RFQS }}" step="1" inputmode="numeric" required
                                   value="{{ old('rfq_count', 1) }}" class="form-control @error('rfq_count', 'rfqRequest') is-invalid @enderror">
                            @error('rfq_count', 'rfqRequest')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-sm-8 col-lg-7">
                            <label for="rfq-reason" class="form-label small">Why <span class="text-muted-soft">(optional)</span></label>
                            <textarea name="reason" id="rfq-reason" rows="2" maxlength="{{ \App\Models\RfqRequest::MAX_TEXT }}"
                                      placeholder="For example: I've finished everything assigned to me."
                                      class="form-control @error('reason', 'rfqRequest') is-invalid @enderror">{{ old('reason') }}</textarea>
                            @error('reason', 'rfqRequest')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="col-lg-3 d-flex align-items-end">
                            <button type="submit" class="btn btn-primary w-100"><i class="bi bi-send"></i> Send request</button>
                        </div>
                    </div>
                    <p class="small text-muted-soft mt-2 mb-0">HBDs Operations will see that you have {{ trans_choice('1 part|:count parts', $yourPending, ['count' => $yourPending]) }} to work on now.</p>
                </form>
            @endif
        </div>

        <div class="card mb-4">
            <div class="card-header">Your requests</div>
            <div class="table-responsive">
                <table class="table table-hover mb-0" data-your-requests>
                    <thead>
                        <tr>
                            <th>Sent</th>
                            <th class="text-end">Asked for</th>
                            <th>Why</th>
                            <th>Status</th>
                            <th>Answer</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($yourRequests as $yours)
                            <tr id="rfq-request-{{ $yours->id }}" data-rfq-request="{{ $yours->id }}">
                                <td class="text-nowrap">{{ $at($yours->created_at) }}</td>
                                <td class="text-end text-nowrap">{{ $rfqs($yours->rfq_count) }}</td>
                                <td class="small rfq-request-reason">{{ $yours->reason ?? '—' }}</td>
                                <td><span class="badge {{ $yours->statusBadgeClass() }}">{{ $yours->statusLabel() }}</span></td>
                                <td class="small">
                                    @if ($yours->responded_at)
                                        @if ($yours->status === \App\Models\RfqRequest::APPROVED)
                                            <div class="fw-semibold">{{ $rfqs($yours->approved_count) }} will be assigned to you</div>
                                        @endif
                                        @if ($yours->response)
                                            <div class="rfq-request-reason">{{ $yours->response }}</div>
                                        @endif
                                        <div class="text-muted-soft">{{ $yours->respondedBy?->name ?? 'Someone' }} · {{ $at($yours->responded_at) }}</div>
                                    @else
                                        <span class="text-muted-soft">—</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="text-center text-muted-soft py-4">You haven't asked for more RFQs yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($yourRequests->hasPages())
                <div class="card-footer bg-white">{{ $yourRequests->links() }}</div>
            @endif
        </div>
    @endif

    @if ($answers)
        <div class="card mb-4" id="waiting">
            <div class="card-header d-flex align-items-center justify-content-between">
                <span><i class="bi bi-inbox"></i> Waiting for an answer</span>
                <span class="badge {{ $waiting->isNotEmpty() ? 'badge-soft-warning' : 'badge-soft-secondary' }}">{{ $waiting->count() }}</span>
            </div>
            @forelse ($waiting as $asked)
                @php
                    // The answer that failed to save, with its errors — this request's only.
                    $isThisOne = (int) old('rfq_request_id') === $asked->id;
                    $answerErrors = $isThisOne ? $errors->getBag('rfqResponse') : new \Illuminate\Support\MessageBag;
                    $person = $asked->user;
                @endphp
                <div class="card-body rfq-request-item" id="rfq-request-{{ $asked->id }}" data-rfq-request="{{ $asked->id }}">
                    <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
                        <div>
                            <span class="d-inline-flex align-items-center gap-2">
                                <x-avatar :user="$person" class="assignee-avatar" />
                                <span><strong>{{ $person->name }}</strong> asked for <strong>{{ trans_choice('1 more RFQ|:count more RFQs', $asked->rfq_count, ['count' => $asked->rfq_count]) }}</strong></span>
                            </span>
                            <div class="small text-muted-soft mt-1">Sent {{ $at($asked->created_at) }}</div>
                        </div>
                        <div class="small text-end" data-workload>
                            <div>Parts to work on when they asked: <strong>{{ $asked->pending_when_asked }}</strong></div>
                            <div>Now: <strong>{{ $pendingNow[$asked->user_id] ?? 0 }}</strong></div>
                        </div>
                    </div>
                    @if ($asked->reason)
                        <div class="mt-2 rfq-request-reason">{{ $asked->reason }}</div>
                    @endif

                    <form method="POST" action="{{ route('admin.rfq-requests.respond', $asked) }}" class="row g-2 align-items-start mt-2" data-respond-form>
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="rfq_request_id" value="{{ $asked->id }}">
                        <div class="col-sm-4 col-lg-2">
                            <label for="approved-count-{{ $asked->id }}" class="form-label small mb-1">RFQs to assign</label>
                            <input type="number" name="approved_count" id="approved-count-{{ $asked->id }}" min="1" max="{{ \App\Models\RfqRequest::MAX_RFQS }}" step="1" inputmode="numeric"
                                   value="{{ $isThisOne ? old('approved_count') : $asked->rfq_count }}"
                                   @class(['form-control form-control-sm', 'is-invalid' => $answerErrors->has('approved_count')])>
                            @if ($answerErrors->has('approved_count'))
                                <div class="invalid-feedback">{{ $answerErrors->first('approved_count') }}</div>
                            @endif
                        </div>
                        <div class="col-sm-8 col-lg-6">
                            <label for="response-{{ $asked->id }}" class="form-label small mb-1">Message <span class="text-muted-soft">(needed to decline)</span></label>
                            <textarea name="response" id="response-{{ $asked->id }}" rows="1" maxlength="{{ \App\Models\RfqRequest::MAX_TEXT }}"
                                      @class(['form-control form-control-sm', 'is-invalid' => $answerErrors->has('response')])>{{ $isThisOne ? old('response') : '' }}</textarea>
                            @if ($answerErrors->has('response'))
                                <div class="invalid-feedback">{{ $answerErrors->first('response') }}</div>
                            @endif
                        </div>
                        <div class="col-lg-4 d-flex flex-wrap gap-2 align-items-end align-self-end">
                            <button type="submit" name="decision" value="approve" class="btn btn-sm btn-primary"><i class="bi bi-check2"></i> Approve</button>
                            <button type="submit" name="decision" value="decline" class="btn btn-sm btn-outline-danger"><i class="bi bi-x-lg"></i> Decline</button>
                        </div>
                        @if ($answerErrors->has('decision'))
                            <div class="col-12 text-danger small" role="alert">{{ $answerErrors->first('decision') }}</div>
                        @endif
                    </form>
                </div>
            @empty
                <div class="card-body text-center text-muted-soft py-4">No requests are waiting. When someone in Sourcing asks for more RFQs, it shows here.</div>
            @endforelse
        </div>

        <div class="card mb-4">
            <div class="card-header">Answered</div>
            <div class="table-responsive">
                <table class="table table-hover mb-0" data-answered-requests>
                    <thead>
                        <tr>
                            <th>Asked by</th>
                            <th>Sent</th>
                            <th class="text-end">Asked for</th>
                            <th>Status</th>
                            <th>Answer</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($answered as $done)
                            <tr id="rfq-request-{{ $done->id }}" data-rfq-request="{{ $done->id }}">
                                <td>
                                    <span class="d-inline-flex align-items-center gap-2">
                                        <x-avatar :user="$done->user" class="assignee-avatar" />
                                        <span>{{ $done->user->name }}</span>
                                    </span>
                                    @if ($done->reason)
                                        <div class="small text-muted-soft rfq-request-reason mt-1">{{ $done->reason }}</div>
                                    @endif
                                </td>
                                <td class="text-nowrap">{{ $at($done->created_at) }}</td>
                                <td class="text-end text-nowrap">{{ $rfqs($done->rfq_count) }}</td>
                                <td><span class="badge {{ $done->statusBadgeClass() }}">{{ $done->statusLabel() }}</span></td>
                                <td class="small">
                                    @if ($done->responded_at)
                                        @if ($done->status === \App\Models\RfqRequest::APPROVED)
                                            <div class="fw-semibold">{{ $rfqs($done->approved_count) }} to assign</div>
                                        @endif
                                        @if ($done->response)
                                            <div class="rfq-request-reason">{{ $done->response }}</div>
                                        @endif
                                        <div class="text-muted-soft">{{ $done->respondedBy?->name ?? 'Someone' }} · {{ $at($done->responded_at) }}</div>
                                    @else
                                        <span class="text-muted-soft">Withdrawn {{ $at($done->updated_at) }}</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="text-center text-muted-soft py-4">Nothing answered yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($answered->hasPages())
                <div class="card-footer bg-white">{{ $answered->links() }}</div>
            @endif
        </div>
    @endif
@endsection
