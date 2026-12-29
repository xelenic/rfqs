{{--
    A Sourcing member's dashboard — their own parts of open RFQs: what's on
    their plate, what's with Data Entry, what came back, and what they were
    given most recently — each on their clock with its time against its
    target, sourcing it or finalizing it (_time_vs_target), as Admin's
    ongoing tasks have it. See DashboardController::sourcingOverview().

    Their supplier calls for a day are entered here, for the Sourcing Summary
    report (SourcingDayFigureController::updateOwnCalls()).

    How many RFQs have come in through the system, and reached them, with the
    way to ask HBDs Operations for more and their latest request's answer
    (RfqRequestController).

    Expects: $overview, $notifications, $callsDay ("Y-m-d"), $callsFigure,
    $received (Rfq::receivedFigures()), $yourReceived (today, month),
    $latestRequest (RfqRequest|null).
--}}
@extends('layouts.app')

@section('title', 'Dashboard')

@section('content')
    @include('admin.dashboard._header', ['subtitle' => "Here's what's on your plate."])

    <div class="row g-3 mb-4">
        @foreach ([
            [
                'label' => 'Assigned to You', 'value' => $overview['assigned'], 'icon' => 'bi-inboxes', 'iconClass' => '',
                'url' => route('admin.rfqs.index', ['status' => 'Pending']),
                'caption' => $overview['toFinalize'] > 0 ? $overview['toFinalize'].' to finalize' : $overview['done'].' finalized',
                'alert' => false,
            ],
            [
                'label' => 'Pending', 'value' => $overview['pending'], 'icon' => 'bi-hourglass-split', 'iconClass' => 'stat-icon-warning',
                'url' => route('admin.rfqs.index', ['status' => 'Pending']),
                'caption' => collect([
                    $overview['overdue'] > 0 ? $overview['overdue'].' overdue' : null,
                    $overview['urgent'] > 0 ? $overview['urgent'].' urgent' : null,
                ])->filter()->join(' · ') ?: 'None urgent or overdue',
                'alert' => $overview['urgent'] > 0 || $overview['overdue'] > 0,
            ],
            [
                'label' => 'In Review', 'value' => $overview['inReview'], 'icon' => 'bi-clipboard2-check', 'iconClass' => 'stat-icon-violet',
                'url' => route('admin.rfqs.index', ['status' => 'Pending']),
                'caption' => 'With Data Entry',
                'alert' => false,
            ],
            [
                'label' => 'Returned', 'value' => $overview['returned'], 'icon' => 'bi-arrow-counterclockwise', 'iconClass' => 'stat-icon-danger',
                // Data Entry's returns are on Returns, a reviewer's rejections on Rejected.
                'url' => route('admin.rfqs.index', ['status' => 'Pending', 'view' => $overview['rejected'] > 0 && $overview['rejected'] === $overview['returned'] ? 'rejected' : 'returns']),
                'caption' => collect([
                    match (true) {
                        $overview['rejected'] > 0 => trans_choice('1 rejected by a reviewer|:count rejected by a reviewer', $overview['rejected'], ['count' => $overview['rejected']]),
                        $overview['returned'] > 0 => 'Needs rework',
                        default => 'Nothing sent back',
                    },
                    // What's overdue among them — counted here, not under Pending, whose list doesn't show them.
                    $overview['returnedOverdue'] > 0 ? $overview['returnedOverdue'].' overdue' : null,
                ])->filter()->join(' · '),
                'alert' => $overview['returned'] > 0,
            ],
        ] as $card)
            <div class="col-sm-6 col-xl-3">
                <a href="{{ $card['url'] }}" class="stat-card-link">
                    <div class="stat-card d-flex align-items-center justify-content-between">
                        <div>
                            <div class="stat-label">{{ $card['label'] }}</div>
                            <div class="stat-value">{{ $card['value'] }}</div>
                            <div class="stat-caption {{ $card['alert'] ? 'text-danger fw-semibold' : '' }}">{{ $card['caption'] }}</div>
                        </div>
                        <div class="stat-icon {{ $card['iconClass'] }}"><i class="bi {{ $card['icon'] }}"></i></div>
                    </div>
                </a>
            </div>
        @endforeach
    </div>

    <div class="card mb-4" data-rfqs-received>
        <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
            <span><i class="bi bi-inboxes"></i> RFQs received through the system</span>
            @if (auth()->user()->canAskForRfqs())
                @if ($latestRequest?->isWaiting())
                    <a href="{{ route('admin.rfq-requests.index') }}#ask" class="small fw-semibold">Your request <i class="bi bi-arrow-right"></i></a>
                @else
                    <a href="{{ route('admin.rfq-requests.index') }}#ask" class="btn btn-sm btn-outline-primary" data-ask-more><i class="bi bi-plus-circle"></i> Ask for more RFQs</a>
                @endif
            @endif
        </div>
        <div class="card-body">
            @include('admin.dashboard._received_tiles', ['figures' => $received])
            <p class="small text-muted-soft mt-3 mb-0" data-your-received>
                Assigned to you: <strong>{{ trans_choice('1 RFQ|:count RFQs', $yourReceived['today'], ['count' => $yourReceived['today']]) }}</strong> today ·
                <strong>{{ trans_choice('1 RFQ|:count RFQs', $yourReceived['month'], ['count' => $yourReceived['month']]) }}</strong> this month.
            </p>
            @if ($latestRequest)
                @php
                    $askedFor = trans_choice('1 more RFQ|:count more RFQs', $latestRequest->rfq_count, ['count' => $latestRequest->rfq_count]);
                    $requestTone = match ($latestRequest->status) {
                        \App\Models\RfqRequest::APPROVED => 'success',
                        \App\Models\RfqRequest::DECLINED => 'danger',
                        default => 'secondary',
                    };
                @endphp
                <div class="alert alert-{{ $requestTone }} small mt-3 mb-0" data-latest-request="{{ $latestRequest->status }}">
                    @if ($latestRequest->isWaiting())
                        <i class="bi bi-hourglass-split"></i> Your request for {{ $askedFor }} is waiting for HBDs Operations. Sent {{ $latestRequest->created_at->toBusinessTimezone()->format('M d, Y g:i A') }}.
                    @else
                        <i class="bi {{ $latestRequest->status === \App\Models\RfqRequest::APPROVED ? 'bi-check2-circle' : 'bi-x-circle' }}"></i>
                        <strong>{{ $latestRequest->respondedBy?->name ?? 'HBDs Operations' }}</strong>
                        {{ $latestRequest->status === \App\Models\RfqRequest::APPROVED
                            ? 'approved your request for '.$askedFor.': '.trans_choice('1 RFQ|:count RFQs', (int) $latestRequest->approved_count, ['count' => $latestRequest->approved_count]).' will be assigned to you.'
                            : 'declined your request for '.$askedFor.'.' }}
                        @if ($latestRequest->response)
                            <span class="rfq-request-reason">"{{ $latestRequest->response }}"</span>
                        @endif
                        <span class="text-nowrap">· {{ $latestRequest->responded_at?->toBusinessTimezone()->format('M d, Y g:i A') }}</span>
                    @endif
                </div>
            @endif
        </div>
    </div>

    {{-- Their supplier calls for the day: today's, or an earlier day's they pick. --}}
    @include('admin.sourcing_calls._day_form')

    <div class="row g-3">
        <div class="col-xxl-9">
            <div class="card mb-4">
                <div class="card-header d-flex align-items-center justify-content-between">
                    <span>Recently assigned</span>
                    <a href="{{ route('admin.rfqs.index', ['status' => 'Pending']) }}" class="small fw-semibold">View all <i class="bi bi-arrow-right"></i></a>
                </div>

                @if ($overview['recent']->isNotEmpty())
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead>
                                <tr>
                                    <th>RFQ</th>
                                    <th>Priority</th>
                                    <th>Assigned</th>
                                    <th>Status</th>
                                    <th>Time vs target</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($overview['recent'] as $part)
                                    @php
                                        $rfq = $part['rfq'];
                                        $assignment = $part['assignment'];
                                    @endphp
                                    <tr>
                                        <td>
                                            <div class="fw-semibold text-nowrap">{{ $part['label'] }}</div>
                                            <div class="text-muted-soft small">{{ $rfq->subject }}</div>
                                        </td>
                                        <td><span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span></td>
                                        <td class="text-muted-soft text-nowrap">
                                            {{ $assignment->created_at?->toBusinessTimezone()->format('M d, Y') ?? '—' }}
                                            <div class="small">{{ $assignment->created_at?->toBusinessTimezone()->format('g:i A') }}</div>
                                        </td>
                                        <td><span class="badge {{ $assignment->progressBadgeClass() }}">{{ $assignment->progressLabel() }}</span></td>
                                        {{-- On their clock — sourcing it, or finalizing it — against its target; else whose it is now. --}}
                                        <td data-time-vs-target="{{ $part['label'] }}">
                                            @if ($part['timing'])
                                                @include('admin.dashboard._time_vs_target', ['timing' => $part['timing'], 'for' => $part['timing']['for']])
                                            @else
                                                <span class="text-muted-soft small">{{ match ($part['state']) {
                                                    'with_data_entry' => 'With Data Entry',
                                                    'finalized' => 'Finalized',
                                                    default => '—',
                                                } }}</span>
                                            @endif
                                        </td>
                                        {{-- Wrapping when the card's narrow, so they stay in view. --}}
                                        <td class="text-end">
                                            <div class="d-flex flex-wrap justify-content-end align-items-center gap-1 text-nowrap">
                                                <a href="{{ $rfq->detailsUrl($part['part'] ?? null, 'Pending') }}" class="btn btn-sm btn-outline-secondary" title="View details">
                                                    <i class="bi bi-eye"></i>
                                                </a>
                                                @if ($assignment->completed_at === null)
                                                    @include('admin.rfqs._complete_button', ['rfq' => $rfq, 'part' => $part['part'], 'returnTo' => 'dashboard'])
                                                @elseif ($assignment->isAwaitingFinalize())
                                                    @include('admin.rfqs._finalize_actions', ['rfq' => $rfq, 'part' => $part['part'], 'returnTo' => 'dashboard'])
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <div class="card-body text-center py-4">
                        <p class="text-muted-soft mb-0">Nothing has been assigned to you yet.</p>
                    </div>
                @endif
            </div>

            <div class="card mb-4">
                <div class="card-header d-flex align-items-center justify-content-between">
                    <span>Your workload</span>
                    <span class="text-muted-soft small fw-normal">{{ $overview['assigned'] }} {{ $overview['assigned'] === 1 ? 'part' : 'parts' }} on open RFQs</span>
                </div>
                <div class="card-body">
                    @php
                        $workload = [
                            'in_progress' => $overview['inProgress'],
                            'returned' => $overview['returned'],
                            'with_data_entry' => $overview['inReview'],
                            'data_entry_done' => $overview['toFinalize'],
                            'finalized' => $overview['done'],
                        ];
                    @endphp

                    @if ($overview['assigned'] > 0)
                        <div class="workload-bar" role="img"
                             aria-label="{{ collect($workload)->map(fn ($count, $state) => $count.' '.strtolower(\App\Models\RfqAssignment::PROGRESS_LABELS[$state]))->implode(', ') }}">
                            @foreach ($workload as $state => $count)
                                @if ($count > 0)
                                    <span class="workload-seg" data-state="{{ $state }}" style="flex: {{ $count }}"
                                          title="{{ \App\Models\RfqAssignment::PROGRESS_LABELS[$state] }}: {{ $count }}"></span>
                                @endif
                            @endforeach
                        </div>
                    @endif

                    <ul class="workload-legend list-unstyled mb-0">
                        @foreach ($workload as $state => $count)
                            <li>
                                <span class="workload-dot" data-state="{{ $state }}"></span>
                                <span>{{ \App\Models\RfqAssignment::PROGRESS_LABELS[$state] }}</span>
                                <strong>{{ $count }}</strong>
                            </li>
                        @endforeach
                    </ul>
                </div>
            </div>
        </div>

        <div class="col-xxl-3">
            <div class="card mb-4">
                <div class="card-header d-flex align-items-center justify-content-between">
                    <span>Review items</span>
                    <span class="d-flex gap-3">
                        <a href="{{ route('admin.rfqs.index', ['status' => 'Pending', 'view' => 'returns']) }}" class="small fw-semibold">Returns <i class="bi bi-arrow-right"></i></a>
                        <a href="{{ route('admin.rfqs.index', ['status' => 'Pending', 'view' => 'rejected']) }}" class="small fw-semibold">Rejected <i class="bi bi-arrow-right"></i></a>
                    </span>
                </div>
                <div class="card-body">
                    <div class="dash-group-title tone-danger">
                        <i class="bi bi-arrow-counterclockwise"></i> Returned for rework
                        <span class="dash-group-count">{{ $overview['returned'] }}</span>
                    </div>
                    @forelse ($overview['returnedParts'] as $part)
                        <div class="dash-item">
                            <div>
                                <a href="{{ $part['rfq']->detailsUrl($part['assignment']->part_number ?? null, 'Pending') }}" class="fw-semibold">{{ $part['label'] }}</a>
                                <div class="small">{{ $part['rfq']->subject }}</div>
                                @if ($part['assignment']->return_reason)
                                    <div class="rfq-list-subnote rfq-list-subnote-returned">
                                        <i class="bi bi-arrow-counterclockwise"></i> {{ $part['assignment']->return_reason }}
                                        @if ($part['assignment']->returnLineItemsLabel())
                                            <span class="text-nowrap" data-return-line-items>· {{ $part['assignment']->returnLineItemsLabel() }}</span>
                                        @endif
                                    </div>
                                @endif
                                <div class="text-muted-soft small">Returned {{ $part['assignment']->returned_at?->toBusinessTimezone()->format('M d, Y g:i A') ?? '' }}</div>
                            </div>
                        </div>
                    @empty
                        <p class="text-muted-soft small mb-0">Nothing has been sent back.</p>
                    @endforelse

                    <div class="dash-group-title tone-violet mt-4">
                        <i class="bi bi-clipboard2-check"></i> With Data Entry
                        <span class="dash-group-count">{{ $overview['inReview'] }}</span>
                    </div>
                    @forelse ($overview['inReviewParts'] as $part)
                        <div class="dash-item">
                            <div>
                                <a href="{{ $part['rfq']->detailsUrl($part['assignment']->part_number ?? null, 'Pending') }}" class="fw-semibold">{{ $part['label'] }}</a>
                                <div class="small">{{ $part['rfq']->subject }}</div>
                                <div class="text-muted-soft small">You completed it {{ $part['assignment']->completed_at?->toBusinessTimezone()->format('M d, Y g:i A') ?? '' }}</div>
                            </div>
                        </div>
                    @empty
                        <p class="text-muted-soft small mb-0">Nothing is waiting on Data Entry.</p>
                    @endforelse
                </div>
            </div>

            @include('admin.dashboard._notifications')
        </div>
    </div>

    @include('admin.rfqs._complete_modal')
    @include('admin.rfqs._finalize_modal')
@endsection
