@php
    $pageTitle = match (true) {
        // What a reviewer rejected back to the role (RfqController::index(),
        // $onRejectedPage); everything else sent back is on their Returns.
        $onRejectedPage => 'Rejected',
        $onDataEntryReturnsPage => 'Returns',
        $scopedToReturns => 'Returns',
        $scopedToBdReturns => 'Returns',
        $scopedToSeniorOpsReturns => 'Returns',
        $scopedToHeadOfBdReturns => 'Returns',
        $scopedToGmAssistantReturns => 'Returns',
        $scopedToSeniorOpsReview => 'Review',
        $sourcingOverview && $scopedToMe => 'Pending RFQs',
        $statusFilter === 'Pending' && $scopedToMe => 'My Pending RFQs',
        $statusFilter === 'Pending' && $scopedToDataEntry => 'Ready for Data Entry',
        $statusFilter === 'Pending' && $scopedToUnassigned => 'Unassigned RFQs',
        $statusFilter === 'Pending' && $scopedToHeadOfBdReview => 'Review',
        $statusFilter === 'Pending' && $scopedToGmAssistant => 'Review',
        $statusFilter === 'Pending' && $scopedToGmReview => 'Review',
        $statusFilter === 'Pending' && $scopedToBdClosing => 'Ready to Close',
        $statusFilter === 'Pending' => 'Pending RFQs',
        $statusFilter === 'Completed' => 'Closed RFQs',
        $statusFilter === \App\Models\Rfq::ON_HOLD => 'On Hold RFQs',
        $statusFilter === \App\Models\Rfq::CANCELLED => 'Cancelled RFQs',
        default => 'All RFQs',
    };

    // The one shared reject modal (_reject_modal) works for whichever of the
    // review and closing queues is showing — its route name and the stages it
    // can send an RFQ back to (Rfq::rejectTargetStages()) both follow from
    // which.
    $rejectFromStage = match (true) {
        // Senior Operations' Returns and Rejected pages decide what was sent back to their review, right there.
        $scopedToSeniorOpsReview, $scopedToSeniorOpsReturns => 'senior_ops_review',
        $scopedToHeadOfBdReview, $scopedToHeadOfBdReturns => 'head_of_bd_review',
        $scopedToGmAssistant, $scopedToGmAssistantReturns => 'gm_assistant',
        $scopedToGmReview => 'gm_review',
        $scopedToBdClosing => 'bd_closing',
        default => null,
    };
    $rejectRouteName = match ($rejectFromStage) {
        'senior_ops_review' => 'admin.rfqs.reject-senior-ops',
        'head_of_bd_review' => 'admin.rfqs.reject-head-of-bd',
        'gm_assistant' => 'admin.rfqs.reject-gm-assistant',
        'gm_review' => 'admin.rfqs.reject-gm',
        'bd_closing' => 'admin.rfqs.reject-bd',
        default => null,
    };
    $rejectTargetStages = $rejectFromStage ? \App\Models\Rfq::rejectTargetStages($rejectFromStage) : [];
    $rejectRole = match ($rejectFromStage) {
        'senior_ops_review' => 'HBDs Operations',
        'head_of_bd_review' => 'Head of Business Development',
        'gm_assistant' => 'GMs Operations',
        'gm_review' => 'General Manager',
        'bd_closing' => 'Business Development',
        default => null,
    };

    // Business Development can see that Sourcing/Operations assignment
    // exists on an RFQ, but the controls are blurred and inert for them —
    // that's a deliberate role-specific UI choice, not a permission gap.
    $restrictAssignment = auth()->user()->hasRole('Business Development');

    // Sourcing never gets access to the assign controls at all — it's a
    // receiving role, not an assigning one — enforced server-side too, see
    // RfqController::assign()/assignOperations().
    $canSeeAssignButtons = ! auth()->user()->hasRole('Sourcing');

    // Operations doesn't need a separate "Assign Operations" picker — when
    // they assign Sourcing, they're implicitly recorded as the one routing
    // it (see RfqController::assign()), so just the one button is shown.
    // Admin isn't offered it either: it's only a way to name someone in
    // Operations, which is Operations' own call.
    $canSeeAssignOperationsButton = $canSeeAssignButtons && ! auth()->user()->hasAnyRole(['HBDs Operations', 'Admin']);
@endphp

@extends('layouts.app')

{{-- On one of Admin's per-role pages, say whose it is. --}}
@section('title', $lensRole ? $pageTitle.' · '.$lensRole : $pageTitle)

@section('content')
    {{-- Data Entry's countdown to Senior Operations hearing they haven't started. --}}
    @if ($myDataEntryIdle)
        @include('admin.rfqs._data_entry_idle_banner', ['idle' => $myDataEntryIdle])
    @endif
    {{-- GM Assistant's, the same (User::gmAssistantIdleness()). --}}
    @if ($myGmAssistantIdle)
        @include('admin.rfqs._data_entry_idle_banner', ['idle' => $myGmAssistantIdle])
    @endif

    <div class="card">
        <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
            @include('admin.rfqs._list_filters')

            @can('rfqs.create')
                <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#createRfqModal">
                    <i class="bi bi-plus-lg"></i> Add RFQ
                </button>
            @endcan
        </div>

        {{-- All RFQs narrowed to what a dashboard card counted (?show=,
             RfqController::ALL_RFQS_VIEWS), to a status (?state=,
             Rfq::STATUS_FILTERS) and/or to who made them (?creator=): what,
             over which dates, by whom, how many. --}}
        @if ($allRfqsView || $allRfqsStatus || $allRfqsCreator)
            @php
                $viewDay = fn (string $date) => \Carbon\CarbonImmutable::parse($date)->format('M j, Y');
                $viewDates = match (true) {
                    $allRfqsView === null => '',
                    $allRfqsView['from'] !== null && $allRfqsView['from'] === $allRfqsView['to'] => ' on '.$viewDay($allRfqsView['from']),
                    $allRfqsView['from'] !== null && $allRfqsView['to'] !== null => ' from '.$viewDay($allRfqsView['from']).' to '.$viewDay($allRfqsView['to']),
                    $allRfqsView['from'] !== null => ' since '.$viewDay($allRfqsView['from']),
                    $allRfqsView['to'] !== null => ' up to '.$viewDay($allRfqsView['to']),
                    default => '',
                };
                // What Overdue, Due soon and Deadline exceeded go by.
                $statusHint = match ($allRfqsStatus) {
                    'overdue' => ' (a task running past its target)',
                    'due_soon' => ' (a task with under a quarter of its target left)',
                    'exceeded' => ' (a task past its target now, or a step finished late — as on Time Spent)',
                    default => '',
                };
                $listedCount = $rfqs->total().' '.($rfqs->total() === 1 ? 'RFQ' : 'RFQs');
            @endphp
            <div class="list-view-note" @if ($allRfqsView) data-all-rfqs-view="{{ $allRfqsView['show'] }}" @endif @if ($allRfqsStatus) data-all-rfqs-status="{{ $allRfqsStatus }}" @endif @if ($allRfqsCreator) data-all-rfqs-creator="{{ $allRfqsCreator }}" @endif>
                <i class="bi bi-funnel-fill" aria-hidden="true"></i>
                @if ($allRfqsView === null && $allRfqsStatus === null)
                    <span>Showing RFQs created by <strong>{{ $allRfqsCreatorLabel }}</strong> — {{ $listedCount }}.</span>
                @elseif ($allRfqsStatus === null)
                    <span>Showing <strong>{{ $allRfqsView['label'] }}</strong>{{ $viewDates }}@if ($allRfqsCreator), created by <strong>{{ $allRfqsCreatorLabel }}</strong>@endif — {{ $listedCount }}.</span>
                @elseif ($allRfqsView === null)
                    <span>Showing RFQs with status <strong>{{ $allRfqsStatuses[$allRfqsStatus] }}</strong>{{ $statusHint }}@if ($allRfqsCreator), created by <strong>{{ $allRfqsCreatorLabel }}</strong>@endif — {{ $listedCount }}.</span>
                @else
                    <span>Showing <strong>{{ $allRfqsView['label'] }}</strong>{{ $viewDates }}, status <strong>{{ $allRfqsStatuses[$allRfqsStatus] }}</strong>{{ $statusHint }}@if ($allRfqsCreator), created by <strong>{{ $allRfqsCreatorLabel }}</strong>@endif — {{ $listedCount }}.</span>
                @endif
                <a href="{{ request()->fullUrlWithoutQuery(['show', 'show_from', 'show_to', 'state', 'creator', 'page']) }}" class="ms-auto">Show all RFQs</a>
            </div>
        @endif

        @if ($sourcingOverview && ($scopedToMe || $scopedToReturns))
            {{-- Admin looking at Sourcing's queues: every member's open
                 parts rather than one person's own. --}}
            @include('admin.rfqs._sourcing_overview')
        @elseif ($scopedToDataEntry)
            {{-- Data Entry's queue — one row per Sourcing assignee's
                 completed part, shown as soon as *they* mark it done, each
                 by each, rather than waiting for every assignee on a split
                 RFQ to finish. See RfqController::index() ($bySourcingRfqs). --}}
            {{-- Two tabs, like Senior Operations' Unassigned and Assigned:
                 Ready — the queue — and Completed: what they've sent to
                 finalize, following it on from there. Each counts its parts,
                 and the tab is kept in the address (?tab=). See
                 RfqController::index() ($dataEntryTab). --}}
            {{-- Their Rejected page ($onRejectedPage) is the Ready table alone,
                 with just the parts Sourcing (at Finalize) or a reviewer rejected back to them — which
                 are on it, and only it, till they send them on. Their Returns
                 page ($onDataEntryReturnsPage) is the same, for the parts the
                 Head of Business Development or the General Manager Returned. --}}
            @php
                $deSentBackPage = $onRejectedPage || $onDataEntryReturnsPage;
                $deOnCompleted = ! $deSentBackPage && $dataEntryTab === 'completed';
                $deListedParts = fn ($rfq) => $rfq->assignees->whereNull('pivot.status')->whereNotNull('pivot.completed_at')->whereNull('pivot.data_entry_completed_at')
                    ->filter(fn ($assignee) => $rfq->partIsForDataEntryUser($assignee->pivot->part_number, auth()->user()) && match (true) {
                        $onRejectedPage => $assignee->pivot->isRejectedTo('data_entry'),
                        $onDataEntryReturnsPage => $assignee->pivot->isReturnedTo('data_entry'),
                        default => $assignee->pivot->part_rejected_to !== 'data_entry',
                    });
            @endphp
            @unless ($deSentBackPage)
            <ul class="nav nav-pills rfq-view-toggle m-3 mb-0" role="tablist">
                <li class="nav-item" role="presentation">
                    <button class="nav-link {{ $deOnCompleted ? '' : 'active' }}" data-bs-toggle="pill" data-bs-target="#rfq-de-ready" data-de-tab="ready" data-tab-default type="button" role="tab" aria-selected="{{ $deOnCompleted ? 'false' : 'true' }}">
                        <i class="bi bi-inbox"></i> Ready <span class="rfq-tab-count">{{ $dataEntryCounts['ready'] }}</span>
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link {{ $deOnCompleted ? 'active' : '' }}" data-bs-toggle="pill" data-bs-target="#rfq-de-completed" data-de-tab="completed" type="button" role="tab" aria-selected="{{ $deOnCompleted ? 'true' : 'false' }}">
                        <i class="bi bi-check2-all"></i> Completed <span class="rfq-tab-count">{{ $dataEntryCounts['completed'] }}</span>
                    </button>
                </li>
            </ul>
            @endunless

            <div class="tab-content">
                <div class="tab-pane fade {{ $deOnCompleted ? '' : 'show active' }}" id="rfq-de-ready" role="tabpanel">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead>
                                <tr>
                                    <th>WC Number</th>
                                    <th>RFQ Number</th>
                                    <th>Subject</th>
                                    <th>Priority</th>
                                    <th>Time Left</th>
                                    <th>Sourcing</th>
                                    <th>Assigned At</th>
                                    <th>Completed At</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($bySourcingRfqs as $rfq)
                                    {{-- Only the parts theirs to take: given to them by name, or to anyone in Data Entry (Admin: all). --}}
                                    @foreach ($deListedParts($rfq) as $assignee)
                                        {{-- Clicking the row opens a quick-detail modal scoped to
                                             this one assignee (subject, description, their own
                                             comments only — other split sourcers' comments stay
                                             out of it) — handled in admin.js rather than
                                             data-bs-toggle directly on the row, so the nested Mark
                                             Complete button still works on its own. --}}
                                        {{-- A started part is running: the row glows, shifting colour,
                                             and counts down its priority's target — both paused
                                             outside working hours (admin.js). --}}
                                        @php
                                            $deCountdown = $rfq->dataEntryCountdown($assignee->pivot->part_number);
                                            // Whoever started on it: their working hours, own extra hours included.
                                            $isOffHours = ! \App\Models\Setting::isWorkingTime(now(), $assignee->pivot->data_entry_started_by);
                                        @endphp
                                        <tr @class(['js-de-sourcing-row', 'rfq-running js-running-row' => $deCountdown, 'is-paused' => $deCountdown && $isOffHours]) data-worker="{{ $assignee->pivot->data_entry_started_by }}" data-bs-target="#rfq-detail-modal-{{ $rfq->id }}-p{{ $assignee->pivot->part_number }}" role="button" tabindex="0">
                                            <td class="fw-semibold">{{ $rfq->wc_number }}</td>
                                            <td class="text-nowrap">{{ $rfq->partNumberLabel($assignee->pivot->part_number) }}</td>
                                            <td>
                                                {{ $rfq->subject }}
                                                {{-- How many line items its Sourcing member said to add. --}}
                                                @if ($assignee->pivot->line_items_to_add)
                                                    <div class="rfq-list-subnote">
                                                        <i class="bi bi-list-ol"></i>
                                                        {{ trans_choice('1 line item to add|:count line items to add', $assignee->pivot->line_items_to_add, ['count' => number_format($assignee->pivot->line_items_to_add)]) }}
                                                    </div>
                                                @endif
                                                {{-- Rejected back to them, by its Sourcing member or a
                                                     reviewer — or its Sourcing member returned it instead
                                                     of finalizing it (Rfq::returnToDataEntry()). --}}
                                                @if ($deSentBackPage)
                                                    @include('admin.rfqs._rejected_note', ['assignment' => $assignee->pivot])
                                                @elseif ($assignee->pivot->data_entry_returned_at)
                                                    <div class="rfq-list-subnote rfq-list-subnote-returned">
                                                        <i class="bi bi-arrow-counterclockwise"></i>
                                                        Returned by Sourcing: {{ $assignee->pivot->data_entry_return_reason }}
                                                    </div>
                                                @endif
                                                {{-- Given to someone in Data Entry by name. --}}
                                                @if ($assignee->pivot->data_entry_assigned_to)
                                                    <div class="rfq-list-subnote rfq-list-subnote-assigned">
                                                        <i class="bi bi-person-check"></i>
                                                        {{ $assignee->pivot->dataEntryReassignedAt() ? 'Reassigned' : 'Assigned' }} to {{ (int) $assignee->pivot->data_entry_assigned_to === auth()->id() ? 'you' : ($assignee->pivot->dataEntryAssignee?->name ?? 'someone in Data Entry') }}@if ($assignee->pivot->dataEntryReassignedAt()) · {{ $assignee->pivot->dataEntryReassignedAt()->toBusinessTimezone()->format('M d, g:i A') }}@endif
                                                    </div>
                                                @endif
                                                @if ($assignee->pivot->hasDataEntryStarted())
                                                    <div class="rfq-list-subnote">
                                                        @if ($assignee->pivot->isDataEntryPaused())
                                                            @php $pausedAt = $assignee->pivot->data_entry_paused_at->toBusinessTimezone(); @endphp
                                                            <span class="running-pill is-on-pause" title="Paused {{ $pausedAt->format('M d, Y g:i A') }}">
                                                                <i class="bi bi-pause-fill"></i>
                                                                <span class="running-pill-label">Paused {{ $pausedAt->isToday() ? $pausedAt->format('g:i A') : $pausedAt->format('M d') }}</span>
                                                            </span>
                                                            {{-- Why, and the document it's waiting on. --}}
                                                            <span class="d-block rfq-list-subnote-paused">
                                                                <i class="bi bi-chat-left-quote"></i> {{ $assignee->pivot->data_entry_pause_reason }}
                                                                @if ($assignee->pivot->data_entry_pause_reference)
                                                                    <span class="text-nowrap"><i class="bi bi-file-earmark-text"></i> {{ $assignee->pivot->data_entry_pause_reference }}</span>
                                                                @endif
                                                            </span>
                                                        @elseif ($deCountdown)
                                                            <span class="running-pill">
                                                                <span class="running-dot"></span>
                                                                <span class="running-pill-label">{{ $isOffHours ? 'Off hours' : 'Running' }}</span>
                                                            </span>
                                                        @else
                                                            <i class="bi bi-play-circle"></i>
                                                        @endif
                                                        Started {{ $assignee->pivot->data_entry_started_at->toBusinessTimezone()->format('M d, g:i A') }}{{ $assignee->pivot->dataEntryStartedBy ? ' by '.$assignee->pivot->dataEntryStartedBy->name : '' }}
                                                    </div>
                                                @endif
                                            </td>
                                            <td><span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span></td>
                                            <td class="text-nowrap">
                                                {{-- Its target — per item times its items, or its
                                                     priority's (Rfq::dataEntryTargetSeconds()) — counting
                                                     down once started, and how it's made up under it. --}}
                                                @include('admin.rfqs._data_entry_target', ['rfq' => $rfq, 'part' => $assignee->pivot->part_number, 'countdown' => $deCountdown, 'pausedCountdown' => $rfq->pausedDataEntryCountdown($assignee->pivot->part_number), 'workerId' => $assignee->pivot->data_entry_started_by])
                                            </td>
                                            <td>{{ $assignee->name }}</td>
                                            <td class="text-muted-soft">{{ $assignee->pivot->created_at?->toBusinessTimezone()->format('M d, Y g:i A') ?? '—' }}</td>
                                            <td class="text-muted-soft">{{ $assignee->pivot->completed_at->toBusinessTimezone()->format('M d, Y g:i A') }}</td>
                                            <td class="text-end text-nowrap">
                                                {{-- Only this one part — see
                                                     RfqController::completeDataEntry() and returnSourcing(),
                                                     which never touch any other part on the same RFQ. Each
                                                     asks for a comment first. --}}
                                                {{-- Send to Finalize once they've started on it; Start
                                                     till then (only in working hours). --}}
                                                <div class="d-inline-flex gap-2">
                                                    {{-- Sent back by a reviewer further on: straight back to them. --}}
                                                    @if ($forwardBack = $rfq->openReturnFor($assignee->pivot->part_number))
                                                        @include('admin.rfqs._forward_back_button', ['rfq' => $rfq, 'returns' => collect([$forwardBack]), 'part' => $assignee->pivot->part_number])
                                                    @endif
                                                    @include('admin.rfqs._complete_button', ['rfq' => $rfq, 'part' => $assignee->pivot->part_number, 'kind' => 'return', 'who' => $assignee->name])
                                                    {{-- Start, Pause and Send to Finalize, or Resume. --}}
                                                    @include('admin.rfqs._data_entry_actions', ['rfq' => $rfq, 'part' => $assignee->pivot->part_number, 'who' => $assignee->name])
                                                </div>
                                            </td>
                                        </tr>
                                    @endforeach
                                @empty
                                    <tr>
                                        <td colspan="9" class="text-center text-muted-soft py-4">
                                            @if ($onRejectedPage)
                                                Nothing's been rejected back to Data Entry — you're all caught up.
                                            @elseif ($onDataEntryReturnsPage)
                                                Nothing's been returned to Data Entry — you're all caught up.
                                            @else
                                                Nothing's been completed by Sourcing yet.
                                            @endif
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    {{-- What the countdowns above tick against — see admin.js. --}}
                    @if ($countdownSchedule)
                        <script type="application/json" id="countdown-schedule">{!! json_encode($countdownSchedule) !!}</script>
                    @endif

                    @if ($bySourcingRfqs->hasPages())
                        <div class="card-footer bg-white">
                            {{ $bySourcingRfqs->links() }}
                        </div>
                    @endif
                </div>

                {{-- What they've sent to finalize — one row a part, latest first,
                     with where it's got to since (RfqAssignment::whereNow()). --}}
                @unless ($deSentBackPage)
                <div class="tab-pane fade {{ $deOnCompleted ? 'show active' : '' }}" id="rfq-de-completed" role="tabpanel">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead>
                                <tr>
                                    <th>WC Number</th>
                                    <th>RFQ Number</th>
                                    <th>Subject</th>
                                    <th>Priority</th>
                                    <th>Sourcing</th>
                                    @if ($dataEntryCompletedBy === null)
                                        <th>Data Entry</th>
                                    @endif
                                    <th>Sent to Finalize</th>
                                    <th class="text-end">Line items added</th>
                                    <th>Where it is now</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($dataEntryCompletedRfqs as $rfq)
                                    @foreach ($rfq->assignees->whereNotNull('pivot.data_entry_completed_at')->when($dataEntryCompletedBy, fn ($parts) => $parts->where('pivot.data_entry_completed_by', $dataEntryCompletedBy))->sortByDesc('pivot.data_entry_completed_at') as $assignee)
                                        @php [$nowLabel, $nowClass] = $rfq->isStopped() ? [$rfq->status, 'badge-soft-secondary'] : $assignee->pivot->whereNow(); @endphp
                                        <tr>
                                            <td class="fw-semibold">{{ $rfq->wc_number }}</td>
                                            <td class="text-nowrap">{{ $rfq->partNumberLabel($assignee->pivot->part_number) }}</td>
                                            <td>{{ $rfq->subject }}</td>
                                            <td><span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span></td>
                                            <td>{{ $assignee->name }}</td>
                                            @if ($dataEntryCompletedBy === null)
                                                <td>{{ $dataEntryNames->get($assignee->pivot->data_entry_completed_by) ?? '—' }}</td>
                                            @endif
                                            <td class="text-muted-soft text-nowrap">{{ $assignee->pivot->data_entry_completed_at->toBusinessTimezone()->format('M d, Y g:i A') }}</td>
                                            <td class="text-end fw-semibold" style="font-variant-numeric: tabular-nums;">{{ $assignee->pivot->data_entry_entries !== null ? number_format($assignee->pivot->data_entry_entries) : '—' }}@if ($assignee->pivot->lineItemsDiscrepancyLabel())<div class="small fw-normal text-danger text-nowrap"><i class="bi bi-exclamation-diamond"></i> {{ $assignee->pivot->lineItemsDiscrepancyLabel() }}</div>@endif</td>
                                            <td><span class="badge {{ $nowClass }}">{{ $nowLabel }}</span></td>
                                            <td class="text-end">
                                                <a href="{{ $rfq->detailsUrl($assignee->pivot->part_number) }}" class="btn btn-sm btn-outline-secondary" title="View details">
                                                    <i class="bi bi-eye"></i>
                                                </a>
                                            </td>
                                        </tr>
                                    @endforeach
                                @empty
                                    <tr>
                                        <td colspan="{{ $dataEntryCompletedBy === null ? 10 : 9 }}" class="text-center text-muted-soft py-4">
                                            {{ $search !== '' ? 'Nothing you\'ve completed matches that search.' : 'Nothing\'s been sent to finalize yet.' }}
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    @if ($dataEntryCompletedRfqs->hasPages())
                        <div class="card-footer bg-white">
                            {{ $dataEntryCompletedRfqs->links() }}
                        </div>
                    @endif
                </div>
                @endunless
            </div>

            @foreach ($bySourcingRfqs as $rfq)
                @foreach ($deListedParts($rfq) as $assignee)
                    @include('admin.rfqs._rfq_detail_modal', ['rfq' => $rfq, 'assignee' => $assignee])
                @endforeach
            @endforeach
        @elseif ($scopedToReturns)
            {{-- Parts Data Entry sent back for rework — or, on the Rejected
                 page ($onRejectedPage), parts a reviewer rejected back —
                 scoped to this Sourcing member and not yet completed again —
                 see RfqController::index() ($scopedToReturns) and
                 Rfq::returnSourcingPart(). They're worked from here: click a row
                 for the part and its comments, or Mark Complete when it's done
                 again — which lands back on this list. They aren't on My
                 Pending RFQs while they're here. Each counts down again from
                 its return, as a new round against the priority's target. --}}
            @php
                $sourcingListView = $onRejectedPage ? 'rejected' : 'returns';
                $myListedParts = fn ($rfq) => $rfq->assignees->where('id', auth()->id())->whereNull('pivot.status')->whereNotNull('pivot.returned_at')->whereNull('pivot.completed_at')
                    ->filter(fn ($assignment) => $assignment->pivot->isRejectedTo('sourcing') === $onRejectedPage);
            @endphp
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th>WC Number</th>
                            <th>RFQ Number</th>
                            <th>Subject</th>
                            <th>Priority</th>
                            <th title="Working time left to mark it complete again — see Settings → Sourcing Targets">Time left</th>
                            <th>{{ $onRejectedPage ? 'Rejected At' : 'Returned At' }}</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rfqs as $rfq)
                            {{-- One row per returned part of mine — someone holding
                                 several parts of a split can have more than one. --}}
                            @foreach ($myListedParts($rfq) as $myAssignment)
                                <tr class="js-de-sourcing-row" data-bs-target="#rfq-detail-modal-{{ $rfq->id }}-p{{ $myAssignment->pivot->part_number }}" role="button" tabindex="0">
                                    <td class="fw-semibold">{{ $rfq->wc_number }}</td>
                                    <td class="text-nowrap">{{ $rfq->partNumberLabel($myAssignment->pivot->part_number) }}</td>
                                    <td>
                                        {{ $rfq->subject }}
                                        @if ($onRejectedPage || $myAssignment->pivot->isReturnedTo('sourcing'))
                                            @include('admin.rfqs._rejected_note', ['assignment' => $myAssignment->pivot])
                                        @elseif ($myAssignment->pivot->return_reason)
                                            <div class="rfq-list-subnote rfq-list-subnote-returned">
                                                <i class="bi bi-arrow-counterclockwise"></i>
                                                {{ $myAssignment->pivot->return_reason }}
                                                @if ($myAssignment->pivot->returnLineItemsLabel())
                                                    <span class="text-nowrap" data-return-line-items>· {{ $myAssignment->pivot->returnLineItemsLabel() }}</span>
                                                @endif
                                            </div>
                                        @endif
                                    </td>
                                    <td><span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span></td>
                                    <td class="text-nowrap">
                                        @php $countdown = $rfq->sourcingCountdown($myAssignment->pivot->part_number); @endphp
                                        @if ($countdown)
                                            @include('admin.rfqs._countdown_badge', ['countdown' => $countdown, 'title' => 'Working time left to mark it complete again', 'workerId' => auth()->id()])
                                        @else
                                            <span class="text-muted-soft">—</span>
                                        @endif
                                    </td>
                                    <td class="text-muted-soft">{{ $myAssignment->pivot->returned_at?->toBusinessTimezone()->format('M d, Y g:i A') ?? '—' }}</td>
                                    <td class="text-end text-nowrap">
                                        <a href="{{ $rfq->detailsUrl($myAssignment->pivot->part_number, 'Pending') }}" class="btn btn-sm btn-outline-secondary" title="View details">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        @if (auth()->user()->canSendSourcingPartsBackToSeniorOps())
                                            @include('admin.rfqs._complete_button', ['rfq' => $rfq, 'part' => $myAssignment->pivot->part_number, 'kind' => 'sourcing_to_ops', 'redirectView' => $sourcingListView])
                                        @endif
                                        @include('admin.rfqs._complete_button', ['rfq' => $rfq, 'part' => $myAssignment->pivot->part_number, 'redirectView' => $sourcingListView])
                                        {{-- Sent back by a reviewer further on: straight back to them. --}}
                                        @if ($forwardBack = $rfq->openReturnFor($myAssignment->pivot->part_number))
                                            @include('admin.rfqs._forward_back_button', ['rfq' => $rfq, 'returns' => collect([$forwardBack]), 'part' => $myAssignment->pivot->part_number])
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        @empty
                            <tr>
                                <td colspan="7" class="text-center text-muted-soft py-4">
                                    @if ($onRejectedPage)
                                        Nothing's been rejected back to you — you're all caught up.
                                    @else
                                        Nothing's been returned to you — you're all caught up.
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{-- What the countdowns above tick against — see admin.js. --}}
            @if ($countdownSchedule)
                <script type="application/json" id="countdown-schedule">{!! json_encode($countdownSchedule) !!}</script>
            @endif

            @foreach ($rfqs as $rfq)
                @foreach ($myListedParts($rfq) as $myAssignment)
                    @include('admin.rfqs._rfq_detail_modal', ['rfq' => $rfq, 'assignee' => $myAssignment, 'redirectView' => $sourcingListView])
                @endforeach
            @endforeach
        @elseif ($scopedToSeniorOpsReview)
            {{-- Senior Operations' second review — one row per Sourcing part that
                 has been through both Sourcing and Data Entry, each approved on
                 its own (and only those: a part still with Sourcing or Data
                 Entry, or already approved, isn't listed). The RFQ escalates to
                 Head of Business Development once every part has been approved.
                 Rejecting sends it back to Senior Operations' own
                 assignment/split step, to redo it. An RFQ kept whole is one row.
                 Sourcing Done is when Sourcing finalized the part, as on the
                 timeline, not when they handed it to Data Entry.
                 See RfqController::index() ($scopedToSeniorOpsReview),
                 Rfq::approveSeniorOpsPart() / rejectPartToStage(). --}}
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th>WC Number</th>
                            <th>RFQ Number</th>
                            <th>Subject</th>
                            <th>Priority</th>
                            <th>Sourcing</th>
                            <th>Sourcing Done</th>
                            <th>Data Entry Done</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($seniorOpsReviewRfqs as $rfq)
                            @php $readyParts = $rfq->assignees->filter(fn ($assignee) => $assignee->pivot->isAwaitingSeniorOpsReview() && ! $assignee->pivot->isStopped()); @endphp
                            @foreach ($readyParts as $assignee)
                                <tr>
                                    <td class="fw-semibold">{{ $rfq->wc_number }}</td>
                                    <td class="text-nowrap">{{ $rfq->partNumberLabel($assignee->pivot->part_number) }}</td>
                                    <td>{{ $rfq->subject }}</td>
                                    <td><span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span></td>
                                    <td>{{ $assignee->name }}</td>
                                    <td class="text-muted-soft">{{ $assignee->pivot->finalized_at->toBusinessTimezone()->format('M d, Y g:i A') }}</td>
                                    <td class="text-muted-soft">
                                        {{ $assignee->pivot->data_entry_completed_at->toBusinessTimezone()->format('M d, Y g:i A') }}
                                        @if ($dataEntryNames->has($assignee->pivot->data_entry_completed_by) || $assignee->pivot->data_entry_entries !== null)
                                            <div class="text-muted-soft small">
                                                {{ collect([
                                                    $dataEntryNames->has($assignee->pivot->data_entry_completed_by) ? 'by '.$dataEntryNames->get($assignee->pivot->data_entry_completed_by) : null,
                                                    $assignee->pivot->data_entry_entries !== null ? trans_choice('1 line item added|:count line items added', $assignee->pivot->data_entry_entries, ['count' => number_format($assignee->pivot->data_entry_entries)]) : null,
                                                ])->filter()->join(' · ') }}
                                            </div>
                                        @endif
                                        @if ($assignee->pivot->lineItemsDiscrepancyLabel())
                                            <div class="small text-danger"><i class="bi bi-exclamation-diamond"></i> {{ $assignee->pivot->lineItemsDiscrepancyLabel() }}</div>
                                        @endif
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <a href="{{ $rfq->detailsUrl($assignee->pivot->part_number, 'Pending') }}" class="btn btn-sm btn-outline-secondary" title="View details">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        {{-- Only this one part, its line items verified first — see
                                             RfqController::approveSeniorOpsPart() and rejectSeniorOps(). --}}
                                        @include('admin.rfqs._senior_ops_approve_button', ['rfq' => $rfq, 'approvePart' => $assignee->pivot->part_number])
                                        <button type="button" class="btn btn-sm btn-outline-danger js-reject-rfq"
                                                data-bs-toggle="modal" data-bs-target="#rejectRfqModal"
                                                data-action="{{ route('admin.rfqs.reject-senior-ops', $rfq) }}"
                                                data-rfq-id="{{ $rfq->id }}"
                                                data-part="{{ $assignee->pivot->part_number }}"
                                                data-label="{{ $rfq->partNumberLabel($assignee->pivot->part_number) }}">
                                            <i class="bi bi-arrow-counterclockwise"></i> Reject
                                        </button>
                                    </td>
                                </tr>
                            @endforeach
                            @if ($readyParts->isEmpty())
                                {{-- At its review stage with no part of its own to list: the RFQ
                                     as a whole. --}}
                                <tr>
                                    <td class="fw-semibold">{{ $rfq->wc_number }}</td>
                                    <td class="text-nowrap">{{ $rfq->rfq_number }}</td>
                                    <td>{{ $rfq->subject }}</td>
                                    <td><span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span></td>
                                    <td class="text-muted-soft">—</td>
                                    <td class="text-muted-soft">—</td>
                                    <td class="text-muted-soft">
                                        {{ $rfq->data_entry_completed_at?->toBusinessTimezone()->format('M d, Y g:i A') ?? '—' }}
                                        @if ($rfq->dataEntryCompletedBy)
                                            <div class="text-muted-soft small">by {{ $rfq->dataEntryCompletedBy->name }}</div>
                                        @endif
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <a href="{{ route('admin.rfqs.show', $rfq) }}?status=Pending" class="btn btn-sm btn-outline-secondary" title="View details">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        @include('admin.rfqs._senior_ops_approve_button', ['rfq' => $rfq, 'approvePart' => null])
                                        <button type="button" class="btn btn-sm btn-outline-danger js-reject-rfq"
                                                data-bs-toggle="modal" data-bs-target="#rejectRfqModal"
                                                data-action="{{ route('admin.rfqs.reject-senior-ops', $rfq) }}"
                                                data-rfq-id="{{ $rfq->id }}">
                                            <i class="bi bi-arrow-counterclockwise"></i> Reject
                                        </button>
                                    </td>
                                </tr>
                            @endif
                        @empty
                            <tr>
                                <td colspan="8" class="text-center text-muted-soft py-4">
                                    Nothing's waiting on your review right now.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if ($seniorOpsReviewRfqs->hasPages())
                <div class="card-footer bg-white">
                    {{ $seniorOpsReviewRfqs->links() }}
                </div>
            @endif
        @elseif ($scopedToHeadOfBdReview || $scopedToHeadOfBdReturns)
            {{-- Head of Business Development's approval queue — one row per part
                 Senior Operations has approved, each as it comes rather than once
                 the whole RFQ has been. Approving a part is on its own; the RFQ
                 escalates to GM Assistant once every part has been approved.
                 Rejecting sends just that part back to an earlier stage with a
                 reason. An RFQ kept whole is one row. See RfqController::index()
                 ($scopedToHeadOfBdReview), Rfq::approveHeadOfBdPart() /
                 rejectPartToStage().

                 Their Returns page is the same queue for what the General Manager
                 sent back to them, decided the same way — listed there, with who,
                 why and when, and only there ($scopedToHeadOfBdReturns,
                 Rfq::scopeReturnedToHeadOfBd()). --}}
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th>WC Number</th>
                            <th>RFQ Number</th>
                            <th>Subject</th>
                            <th>Priority</th>
                            <th>Sourcing</th>
                            <th>{{ $scopedToHeadOfBdReturns ? ($onRejectedPage ? 'Rejected At' : 'Returned At') : 'Approved by Senior Operations' }}</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rfqs as $rfq)
                            @php $readyParts = $rfq->assignees->filter(fn ($assignee) => $assignee->pivot->isAwaitingHeadOfBdReview() && ! $assignee->pivot->isStopped()); @endphp
                            @foreach ($readyParts as $assignee)
                                @php $partLabel = $rfq->partNumberLabel($assignee->pivot->part_number); @endphp
                                <tr>
                                    <td class="fw-semibold">{{ $rfq->wc_number }}</td>
                                    <td class="text-nowrap">{{ $partLabel }}</td>
                                    <td>
                                        {{ $rfq->subject }}
                                        @if ($scopedToHeadOfBdReturns)
                                            @include('admin.rfqs._sent_back_note', ['rfq' => $rfq])
                                        @endif
                                    </td>
                                    <td><span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span></td>
                                    <td>{{ $assignee->name }}</td>
                                    <td class="text-muted-soft">
                                        @if ($scopedToHeadOfBdReturns)
                                            {{ $rfq->rejected_at?->toBusinessTimezone()->format('M d, Y g:i A') ?? '—' }}
                                        @else
                                            {{ $assignee->pivot->senior_ops_reviewed_at->toBusinessTimezone()->format('M d, Y g:i A') }}
                                            @if ($seniorOpsNames->has($assignee->pivot->senior_ops_reviewed_by))
                                                <div class="text-muted-soft small">by {{ $seniorOpsNames->get($assignee->pivot->senior_ops_reviewed_by) }}</div>
                                            @endif
                                            {{-- What they counted approving it (_senior_ops_approve_modal). --}}
                                            @if ($assignee->pivot->verifiedLineItems() !== null)
                                                <div class="text-muted-soft small"><i class="bi bi-list-check"></i> {{ trans_choice('1 line item verified|:count line items verified', $assignee->pivot->verifiedLineItems(), ['count' => number_format($assignee->pivot->verifiedLineItems())]) }}</div>
                                            @endif
                                        @endif
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <a href="{{ $rfq->detailsUrl($assignee->pivot->part_number, 'Pending') }}" class="btn btn-sm btn-outline-secondary" title="View details">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        @if ($scopedToHeadOfBdReturns && ($forwardBack = $rfq->openReturnFor($assignee->pivot->part_number)))
                                            @include('admin.rfqs._forward_back_button', ['rfq' => $rfq, 'returns' => collect([$forwardBack]), 'part' => $assignee->pivot->part_number])
                                        @endif
                                        {{-- Only this one part, its line items finalized first — see
                                             RfqController::approveHeadOfBdPart() and rejectHeadOfBd(). --}}
                                        @include('admin.rfqs._head_of_bd_approve_button', ['rfq' => $rfq, 'approvePart' => $assignee->pivot->part_number])
                                        <button type="button" class="btn btn-sm btn-outline-danger js-reject-rfq"
                                                data-bs-toggle="modal" data-bs-target="#rejectRfqModal"
                                                data-action="{{ route('admin.rfqs.reject-head-of-bd', $rfq) }}"
                                                data-rfq-id="{{ $rfq->id }}"
                                                data-part="{{ $assignee->pivot->part_number }}"
                                                data-label="{{ $partLabel }}">
                                            <i class="bi bi-arrow-counterclockwise"></i> Reject
                                        </button>
                                        @include('admin.rfqs._return_button', ['rfq' => $rfq, 'action' => route('admin.rfqs.reject-head-of-bd', $rfq), 'part' => $assignee->pivot->part_number, 'label' => $partLabel])
                                    </td>
                                </tr>
                            @endforeach
                            @if ($readyParts->isEmpty())
                                {{-- At its review stage with no part of its own to list: the RFQ
                                     as a whole. --}}
                                <tr>
                                    <td class="fw-semibold">{{ $rfq->wc_number }}</td>
                                    <td class="text-nowrap">{{ $rfq->rfq_number }}</td>
                                    <td>
                                        {{ $rfq->subject }}
                                        @if ($scopedToHeadOfBdReturns)
                                            @include('admin.rfqs._sent_back_note', ['rfq' => $rfq])
                                        @endif
                                    </td>
                                    <td><span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span></td>
                                    <td class="text-muted-soft">—</td>
                                    <td class="text-muted-soft">
                                        @if ($scopedToHeadOfBdReturns)
                                            {{ $rfq->rejected_at?->toBusinessTimezone()->format('M d, Y g:i A') ?? '—' }}
                                        @else
                                            {{ $rfq->senior_ops_reviewed_at?->toBusinessTimezone()->format('M d, Y g:i A') ?? '—' }}
                                            @if ($rfq->seniorOpsReviewedBy)
                                                <div class="text-muted-soft small">by {{ $rfq->seniorOpsReviewedBy->name }}</div>
                                            @endif
                                        @endif
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <a href="{{ route('admin.rfqs.show', $rfq) }}?status=Pending" class="btn btn-sm btn-outline-secondary" title="View details">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        @include('admin.rfqs._head_of_bd_approve_button', ['rfq' => $rfq, 'approvePart' => null])
                                        <button type="button" class="btn btn-sm btn-outline-danger js-reject-rfq"
                                                data-bs-toggle="modal" data-bs-target="#rejectRfqModal"
                                                data-action="{{ route('admin.rfqs.reject-head-of-bd', $rfq) }}"
                                                data-rfq-id="{{ $rfq->id }}">
                                            <i class="bi bi-arrow-counterclockwise"></i> Reject
                                        </button>
                                        @include('admin.rfqs._return_button', ['rfq' => $rfq, 'action' => route('admin.rfqs.reject-head-of-bd', $rfq)])
                                    </td>
                                </tr>
                            @endif
                        @empty
                            <tr>
                                <td colspan="7" class="text-center text-muted-soft py-4">
                                    @if ($scopedToHeadOfBdReturns)
                                        Nothing's been {{ $onRejectedPage ? 'rejected back' : 'returned' }} to the Head of Business Development.
                                    @else
                                        Nothing's waiting on your review right now.
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @elseif ($scopedToGmAssistant || $scopedToGmAssistantReturns)
            {{-- GM Assistant's queue — one row per part Head of Business
                 Development has approved, each as it comes rather than once the
                 whole RFQ has been, waiting on their Submit before going on to
                 the General Manager. The
                 RFQ goes on to the General Manager once every part has been
                 through. An RFQ kept whole is one row. See
                 RfqController::index() ($scopedToGmAssistant),
                 Rfq::recordGmAssistantPart().

                 Their Returns page is the same queue for what the General Manager
                 sent back to them, dealt with the same way — listed there, with
                 who, why and when, and only there ($scopedToGmAssistantReturns,
                 Rfq::scopeReturnedToGmAssistant()). --}}
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th>WC Number</th>
                            <th>RFQ Number</th>
                            <th>Subject</th>
                            <th>Priority</th>
                            <th title="Working time left to submit it to the General Manager — see Settings → GM Assistant Time">Time Left</th>
                            <th>Sourcing</th>
                            <th>{{ $scopedToGmAssistantReturns ? ($onRejectedPage ? 'Rejected At' : 'Returned At') : 'Approved by Head of BD' }}</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rfqs as $rfq)
                            @php $readyParts = $rfq->assignees->filter(fn ($assignee) => $assignee->pivot->isAwaitingGmAssistant() && ! $assignee->pivot->isStopped()); @endphp
                            @foreach ($readyParts as $assignee)
                                @php $partLabel = $rfq->partNumberLabel($assignee->pivot->part_number); @endphp
                                <tr>
                                    <td class="fw-semibold">{{ $rfq->wc_number }}</td>
                                    <td class="text-nowrap">{{ $partLabel }}</td>
                                    <td>
                                        {{ $rfq->subject }}
                                        @if ($scopedToGmAssistantReturns)
                                            @include('admin.rfqs._sent_back_note', ['rfq' => $rfq])
                                        @endif
                                        {{-- Started, running or paused — with why — as Data Entry's are. --}}
                                        @if ($assignee->pivot->hasGmAssistantStarted())
                                            <div class="rfq-list-subnote">
                                                @if ($assignee->pivot->isGmAssistantPaused())
                                                    @php $gmaPausedAt = $assignee->pivot->gm_assistant_paused_at->toBusinessTimezone(); @endphp
                                                    <span class="running-pill is-on-pause" title="Paused {{ $gmaPausedAt->format('M d, Y g:i A') }}">
                                                        <i class="bi bi-pause-fill"></i>
                                                        <span class="running-pill-label">Paused {{ $gmaPausedAt->format('M d, Y g:i A') }}</span>
                                                    </span>
                                                    <span class="d-block rfq-list-subnote-paused">
                                                        <i class="bi bi-chat-left-quote"></i> {{ $assignee->pivot->gm_assistant_pause_reason }}
                                                        @if ($assignee->pivot->gm_assistant_pause_reference)
                                                            <span class="text-nowrap"><i class="bi bi-file-earmark-text"></i> {{ $assignee->pivot->gm_assistant_pause_reference }}</span>
                                                        @endif
                                                    </span>
                                                @else
                                                    <span class="running-pill">
                                                        <span class="running-dot"></span>
                                                        <span class="running-pill-label">Running</span>
                                                    </span>
                                                @endif
                                                Started {{ $assignee->pivot->gm_assistant_started_at->toBusinessTimezone()->format('M d, Y g:i A') }}{{ $assignee->pivot->gmAssistantStartedBy ? ' by '.$assignee->pivot->gmAssistantStartedBy->name : '' }}
                                            </div>
                                        @endif
                                    </td>
                                    <td><span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span></td>
                                    <td class="text-nowrap">
                                        {{-- Counts down their target from their Start, ticking in admin.js —
                                             paused outside working hours, and held where it stopped while
                                             they've paused it; till they start, the whole target. Hovering
                                             it shows how it's worked out (_gm_assistant_time_card). --}}
                                        @php
                                            $gmaPart = $assignee->pivot->part_number;
                                            $gmaCountdown = $rfq->gmAssistantCountdown($gmaPart);
                                            $gmaPaused = $gmaCountdown ? null : $rfq->pausedGmAssistantCountdown($gmaPart);
                                            $gmaCardId = 'gma-time-'.$rfq->id.'-p'.$gmaPart;
                                        @endphp
                                        @if ($gmaCountdown || $gmaPaused || ! $assignee->pivot->hasGmAssistantStarted())
                                            <span class="countdown-explained" data-hover-card="{{ $gmaCardId }}" tabindex="0" aria-label="How the time left is worked out">
                                                @if ($gmaCountdown)
                                                    @include('admin.rfqs._countdown_badge', ['countdown' => $gmaCountdown, 'title' => '', 'workerId' => $assignee->pivot->gm_assistant_started_by, 'hoverCard' => true])
                                                @elseif ($gmaPaused)
                                                    <span class="badge sourcing-countdown is-on-pause {{ \App\Models\Setting::countdownBadgeClass($gmaPaused['remaining'], $gmaPaused['target']) }}">
                                                        <i class="bi bi-pause-fill"></i>
                                                        <span class="sourcing-countdown-label">{{ \App\Models\Setting::countdownLabel($gmaPaused['remaining']) }}</span>
                                                    </span>
                                                @else
                                                    <span class="badge badge-soft-secondary de-target">
                                                        <i class="bi bi-stopwatch"></i> {{ \App\Models\Setting::durationLabel($rfq->gmAssistantTargetSeconds($gmaPart)) }}
                                                    </span>
                                                @endif
                                            </span>
                                            @include('admin.rfqs._gm_assistant_time_card', ['id' => $gmaCardId, 'rfq' => $rfq, 'part' => $gmaPart])
                                        @else
                                            <span class="text-muted-soft">—</span>
                                        @endif
                                    </td>
                                    <td>{{ $assignee->name }}</td>
                                    <td class="text-muted-soft">
                                        @if ($scopedToGmAssistantReturns)
                                            {{ $rfq->rejected_at?->toBusinessTimezone()->format('M d, Y g:i A') ?? '—' }}
                                        @else
                                            {{ $assignee->pivot->head_of_bd_approved_at->toBusinessTimezone()->format('M d, Y g:i A') }}
                                            @if ($headOfBdNames->has($assignee->pivot->head_of_bd_approved_by))
                                                <div class="text-muted-soft small">by {{ $headOfBdNames->get($assignee->pivot->head_of_bd_approved_by) }}</div>
                                            @endif
                                            {{-- What they finalized approving it — GM Assistant's target goes by it
                                                 (Rfq::gmAssistantLineItemsFor()). --}}
                                            @if ($assignee->pivot->finalizedLineItems() !== null)
                                                <div class="text-muted-soft small"><i class="bi bi-list-check"></i> {{ trans_choice('1 line item finalized|:count line items finalized', $assignee->pivot->finalizedLineItems(), ['count' => number_format($assignee->pivot->finalizedLineItems())]) }}</div>
                                            @endif
                                        @endif
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <a href="{{ $rfq->detailsUrl($assignee->pivot->part_number, 'Pending') }}" class="btn btn-sm btn-outline-secondary" title="View details">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        {{-- Only this one part: Start, then Pause or Submit — see
                                             RfqController::startGmAssistant() and submitGmAssistantDetails(). --}}
                                        @include('admin.rfqs._gm_assistant_actions', ['rfq' => $rfq, 'part' => $assignee->pivot->part_number, 'myRunningGmAssistant' => $myRunningGmAssistant])
                                        <button type="button" class="btn btn-sm btn-outline-danger js-reject-rfq"
                                                data-bs-toggle="modal" data-bs-target="#rejectRfqModal"
                                                data-action="{{ route($rejectRouteName, $rfq) }}"
                                                data-rfq-id="{{ $rfq->id }}"
                                                data-part="{{ $assignee->pivot->part_number }}"
                                                data-label="{{ $partLabel }}">
                                            <i class="bi bi-arrow-counterclockwise"></i> Reject
                                        </button>
                                    </td>
                                </tr>
                            @endforeach
                            @if ($readyParts->isEmpty())
                                {{-- At their step with no part of its own to list: the RFQ as a
                                     whole. --}}
                                <tr>
                                    <td class="fw-semibold">{{ $rfq->wc_number }}</td>
                                    <td class="text-nowrap">{{ $rfq->rfq_number }}</td>
                                    <td>
                                        {{ $rfq->subject }}
                                        @if ($scopedToGmAssistantReturns)
                                            @include('admin.rfqs._sent_back_note', ['rfq' => $rfq])
                                        @endif
                                    </td>
                                    <td><span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span></td>
                                    <td class="text-muted-soft">—</td>
                                    <td class="text-muted-soft">—</td>
                                    <td class="text-muted-soft">
                                        @if ($scopedToGmAssistantReturns)
                                            {{ $rfq->rejected_at?->toBusinessTimezone()->format('M d, Y g:i A') ?? '—' }}
                                        @else
                                            {{ $rfq->head_of_bd_approved_at?->toBusinessTimezone()->format('M d, Y g:i A') ?? '—' }}
                                            @if ($rfq->headOfBdApprovedBy)
                                                <div class="text-muted-soft small">by {{ $rfq->headOfBdApprovedBy->name }}</div>
                                            @endif
                                        @endif
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <a href="{{ route('admin.rfqs.show', $rfq) }}?status=Pending" class="btn btn-sm btn-outline-secondary" title="View details">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        @include('admin.rfqs._gm_assistant_submit', ['rfq' => $rfq, 'part' => null])
                                        <button type="button" class="btn btn-sm btn-outline-danger js-reject-rfq"
                                                data-bs-toggle="modal" data-bs-target="#rejectRfqModal"
                                                data-action="{{ route($rejectRouteName, $rfq) }}"
                                                data-rfq-id="{{ $rfq->id }}">
                                            <i class="bi bi-arrow-counterclockwise"></i> Reject
                                        </button>
                                    </td>
                                </tr>
                            @endif
                        @empty
                            <tr>
                                <td colspan="8" class="text-center text-muted-soft py-4">
                                    @if ($scopedToGmAssistantReturns)
                                        Nothing's been {{ $onRejectedPage ? 'rejected back' : 'returned' }} to GM Assistant.
                                    @else
                                        Nothing's waiting on you right now.
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{-- What the countdowns above tick against — see admin.js. --}}
            @if ($countdownSchedule)
                <script type="application/json" id="countdown-schedule">{!! json_encode($countdownSchedule) !!}</script>
            @endif
        @elseif ($scopedToGmReview)
            {{-- General Manager's final approval queue — one row per part GM
                 Assistant has submitted,
                 each as it comes rather than once the whole RFQ has been.
                 Approving a part is on its own; the RFQ is ready for Business
                 Development to close once every part has been approved.
                 Rejecting sends it back to any earlier stage, all the way
                 through Business Development itself. An RFQ kept whole is
                 one row. See RfqController::index() ($scopedToGmReview),
                 Rfq::approveGmPart() / rejectPartToStage(). Their Rejected
                 page ($onRejectedPage) is the same table with just the parts
                 Business Development rejected back to them, which are there
                 and only there till they're decided again. --}}
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th>WC Number</th>
                            <th>RFQ Number</th>
                            <th>Subject</th>
                            <th>Created By</th>
                            <th>Priority</th>
                            <th>Sourcing</th>
                            <th>{{ $onRejectedPage ? 'Rejected At' : 'Submitted' }}</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rfqs as $rfq)
                            @php
                                $waitingParts = $rfq->assignees->filter(fn ($assignee) => $assignee->pivot->isAwaitingGmApproval() && ! $assignee->pivot->isStopped());
                                $readyParts = $waitingParts->filter(fn ($assignee) => $assignee->pivot->isRejectedTo('gm_review') === $onRejectedPage);
                            @endphp
                            @foreach ($readyParts as $assignee)
                                @php $partLabel = $rfq->partNumberLabel($assignee->pivot->part_number); @endphp
                                <tr>
                                    <td class="fw-semibold">{{ $rfq->wc_number }}</td>
                                    <td class="text-nowrap">{{ $partLabel }}</td>
                                    <td>
                                        {{ $rfq->subject }}
                                        @if ($onRejectedPage)
                                            @include('admin.rfqs._rejected_note', ['assignment' => $assignee->pivot])
                                        @endif
                                    </td>
                                    <td class="text-nowrap">{{ $rfq->creator?->name ?? '—' }}</td>
                                    <td><span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span></td>
                                    <td>{{ $assignee->name }}</td>
                                    <td class="text-muted-soft">
                                        @if ($onRejectedPage)
                                            {{ $assignee->pivot->part_rejected_at?->toBusinessTimezone()->format('M d, Y g:i A') ?? '—' }}
                                        @else
                                            {{ $assignee->pivot->gm_assistant_completed_at->toBusinessTimezone()->format('M d, Y g:i A') }}
                                            @if ($gmAssistantNames->has($assignee->pivot->gm_assistant_completed_by))
                                                <div class="text-muted-soft small">by {{ $gmAssistantNames->get($assignee->pivot->gm_assistant_completed_by) }}</div>
                                            @endif
                                        @endif
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <a href="{{ $rfq->detailsUrl($assignee->pivot->part_number, 'Pending') }}" class="btn btn-sm btn-outline-secondary" title="View details">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        {{-- Only this one part — see
                                             RfqController::approveGmPart() and rejectGm(). --}}
                                        <form action="{{ route('admin.rfqs.approve-gm-part', $rfq) }}" method="POST" class="d-inline"
                                              data-confirm="Would you like to approve {{ $partLabel }}? The RFQ will be forwarded to Business Development for closure.">
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="part" value="{{ $assignee->pivot->part_number }}">
                                            @include('admin.rfqs._acting_as', ['role' => 'General Manager'])
                                            <button type="submit" class="btn btn-sm btn-success">
                                                <i class="bi bi-check2-circle"></i> Approve
                                            </button>
                                        </form>
                                        <button type="button" class="btn btn-sm btn-outline-danger js-reject-rfq"
                                                data-bs-toggle="modal" data-bs-target="#rejectRfqModal"
                                                data-action="{{ route('admin.rfqs.reject-gm', $rfq) }}"
                                                data-rfq-id="{{ $rfq->id }}"
                                                data-part="{{ $assignee->pivot->part_number }}"
                                                data-label="{{ $partLabel }}">
                                            <i class="bi bi-arrow-counterclockwise"></i> Reject
                                        </button>
                                        @include('admin.rfqs._return_button', ['rfq' => $rfq, 'action' => route('admin.rfqs.reject-gm', $rfq), 'part' => $assignee->pivot->part_number, 'label' => $partLabel])
                                    </td>
                                </tr>
                            @endforeach
                            @if ($waitingParts->isEmpty() && ! $onRejectedPage)
                                {{-- At their step with no part of its own to list: the RFQ as a
                                     whole. --}}
                                <tr>
                                    <td class="fw-semibold">{{ $rfq->wc_number }}</td>
                                    <td class="text-nowrap">{{ $rfq->rfq_number }}</td>
                                    <td>{{ $rfq->subject }}</td>
                                    <td class="text-nowrap">{{ $rfq->creator?->name ?? '—' }}</td>
                                    <td><span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span></td>
                                    <td class="text-muted-soft">—</td>
                                    <td class="text-muted-soft">
                                        {{ $rfq->gm_assistant_completed_at?->toBusinessTimezone()->format('M d, Y g:i A') ?? '—' }}
                                        @if ($rfq->gmAssistantCompletedBy)
                                            <div class="text-muted-soft small">by {{ $rfq->gmAssistantCompletedBy->name }}</div>
                                        @endif
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <a href="{{ route('admin.rfqs.show', $rfq) }}?status=Pending" class="btn btn-sm btn-outline-secondary" title="View details">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        <form action="{{ route('admin.rfqs.approve-gm', $rfq) }}" method="POST" class="d-inline"
                                              data-confirm="Would you like to approve {{ $rfq->rfq_number }}? The RFQ will be forwarded to Business Development for closure.">
                                            @csrf
                                            @method('PATCH')
                                            @include('admin.rfqs._acting_as', ['role' => 'General Manager'])
                                            <button type="submit" class="btn btn-sm btn-success">
                                                <i class="bi bi-check2-circle"></i> Approve
                                            </button>
                                        </form>
                                        <button type="button" class="btn btn-sm btn-outline-danger js-reject-rfq"
                                                data-bs-toggle="modal" data-bs-target="#rejectRfqModal"
                                                data-action="{{ route('admin.rfqs.reject-gm', $rfq) }}"
                                                data-rfq-id="{{ $rfq->id }}">
                                            <i class="bi bi-arrow-counterclockwise"></i> Reject
                                        </button>
                                        @include('admin.rfqs._return_button', ['rfq' => $rfq, 'action' => route('admin.rfqs.reject-gm', $rfq)])
                                    </td>
                                </tr>
                            @endif
                        @empty
                            <tr>
                                <td colspan="8" class="text-center text-muted-soft py-4">
                                    @if ($onRejectedPage)
                                        Nothing's been rejected back to you — you're all caught up.
                                    @else
                                        Nothing's waiting on your approval right now.
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @elseif ($scopedToSeniorOpsReturns)
            {{-- Senior Operations' Returns page — RFQs sent back to them by
                 their own second review, the Head of Business Development,
                 GM Assistant or the General Manager — or by Sourcing or Data
                 Entry on a part — with who, why, and to which of their steps:
                 the assignment (parts freed — pass them straight back to the
                 Sourcing members who had them in one click, or Assign Sourcing
                 again, right here) or the second review (approve it again
                 from the Review page). A row leaves once that's done — see
                 Rfq::scopeReturnedToSeniorOperations(), RfqController::index()
                 ($scopedToSeniorOpsReturns). What a reviewer rejected back is
                 on their Rejected page ($onRejectedPage) instead, laid out the
                 same; Returns keeps a Sourcing part sent back to them — and
                 what they sent back to Business Development for details (Get
                 Details Again), marked as with Business Development, just to
                 follow (Rfq::scopeWithBusinessDevelopmentForDetails()). Once
                 Business Development has fixed one — or one a reviewer sent
                 them — it's back here, never on Unassigned, to assign again
                 (Rfq::isFixedByBusinessDevelopment()), or to ask again. --}}
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th>WC Number</th>
                            <th>RFQ Number</th>
                            <th>Subject</th>
                            <th>Priority</th>
                            <th>Sent back to</th>
                            <th>{{ $onRejectedPage ? 'Rejected At' : 'Returned At' }}</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rfqs as $rfq)
                            @php
                                $withBusinessDevelopment = $rfq->reject_target_stage === 'business_development';
                                $fixedByBusinessDevelopment = $rfq->isFixedByBusinessDevelopment();
                                $backToAssignment = $rfq->reject_target_stage === 'operations' || $fixedByBusinessDevelopment;
                                // A whole RFQ back from Business Development is planned afresh (split_count null) — nothing to pass back.
                                $passBackTo = $backToAssignment && $rfq->split_count !== null ? $rfq->previousHoldersOfOpenParts() : [];
                                $passBackNames = collect($passBackTo)->pluck('name')->unique()->join(', ', ' and ');
                            @endphp
                            <tr>
                                <td class="fw-semibold">{{ $rfq->wc_number }}</td>
                                <td class="text-nowrap">{{ $rfq->rfq_number }}</td>
                                <td>
                                    {{ $rfq->subject }}
                                    <div class="rfq-list-subnote rfq-list-subnote-returned">
                                        <i class="bi bi-arrow-counterclockwise"></i>
                                        @if ($withBusinessDevelopment)
                                            Sent back to Business Development for details{{ $rfq->rejectedBy ? ' by '.$rfq->rejectedBy->name : '' }}: {{ $rfq->reject_reason }}
                                        @elseif ($fixedByBusinessDevelopment)
                                            Sent back to Business Development{{ $rfq->latestRejection?->author ? ' by '.$rfq->latestRejection->author->name : '' }}{{ $rfq->latestRejection ? ': '.$rfq->latestRejection->body : '' }}
                                        @else
                                            {{ $onRejectedPage ? 'Rejected' : ($rfq->wasReturnedNotRejected() ? 'Returned' : 'Sent back') }} by {{ \App\Models\Rfq::stageLabel($rfq->reject_from_stage) }}{{ $rfq->rejectedBy ? ' ('.$rfq->rejectedBy->name.')' : '' }}: {{ $rfq->reject_reason }}
                                        @endif
                                    </div>
                                    @if ($withBusinessDevelopment)
                                        <div class="rfq-list-subnote" data-with-business-development>
                                            <i class="bi bi-hourglass-split"></i> Waiting on Business Development — it's back here to assign once they've fixed it.
                                        </div>
                                    @elseif ($fixedByBusinessDevelopment)
                                        <div class="rfq-list-subnote" data-fixed-by-business-development>
                                            <i class="bi bi-check2-circle"></i> Fixed by Business Development{{ $rfq->bdFixedBy ? ' ('.$rfq->bdFixedBy->name.')' : '' }} — ready to assign again.
                                        </div>
                                    @endif
                                    @if ($rfq->latestRejection)
                                        @include('admin.rfqs._comment_attachments', ['comment' => $rfq->latestRejection])
                                    @endif
                                </td>
                                <td><span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span></td>
                                <td>
                                    @if ($withBusinessDevelopment)
                                        <span class="badge badge-soft-secondary">Business Development</span>
                                    @else
                                        <span class="badge badge-soft-danger">{{ $backToAssignment ? 'Assignment' : '2nd review' }}</span>
                                    @endif
                                </td>
                                <td class="text-muted-soft">{{ ($fixedByBusinessDevelopment ? $rfq->bd_fixed_at : $rfq->rejected_at)?->toBusinessTimezone()->format('M d, Y g:i A') ?? '—' }}</td>
                                <td class="text-end text-nowrap">
                                    <a href="{{ route('admin.rfqs.show', $rfq) }}?status=Pending" class="btn btn-sm btn-outline-secondary" title="View details">
                                        <i class="bi bi-eye"></i>
                                    </a>
                                    {{-- Straight back to the reviewer who sent it, skipping the steps between. --}}
                                    @unless ($withBusinessDevelopment)
                                        @foreach ($rfq->openReturnsTo($rfq->reject_target_stage ?? '') as $returnsFrom)
                                            @include('admin.rfqs._forward_back_button', ['rfq' => $rfq, 'returns' => $returnsFrom, 'part' => null])
                                        @endforeach
                                    @endunless
                                    {{-- With Business Development: nothing to do here till they've fixed it. --}}
                                    @can('rfqs.edit')
                                        @if ($withBusinessDevelopment)
                                        @elseif ($backToAssignment)
                                            {{-- Each freed part straight back to whoever had it — see
                                                 RfqController::passBackToSourcing(). --}}
                                            @if ($passBackTo !== [])
                                                <form action="{{ route('admin.rfqs.pass-back-sourcing', $rfq) }}" method="POST" class="d-inline"
                                                      data-confirm="Pass {{ $rfq->partsLabel(array_keys($passBackTo)) }} back to {{ $passBackNames }}?">
                                                    @csrf
                                                    @method('PATCH')
                                                    @include('admin.rfqs._acting_as', ['role' => 'HBDs Operations'])
                                                    <button type="submit" class="btn btn-sm btn-primary">
                                                        <i class="bi bi-arrow-right-circle"></i> Pass back to {{ $passBackNames }}
                                                    </button>
                                                </form>
                                            @endif
                                            @include('admin.rfqs._assign_sourcing_button', ['rfq' => $rfq, 'restrictAssignment' => false, 'showLabel' => true])
                                            {{-- Still not what they need: ask again, as from Unassigned. --}}
                                            @if ($fixedByBusinessDevelopment)
                                                @include('admin.rfqs._request_details_button', ['rfq' => $rfq])
                                            @endif
                                        @else
                                            {{-- Sent back to their second review: approved, or sent back
                                                 again, right here — it's off their Review page till it's
                                                 dealt with (Rfq::scopeNotSentBackToSeniorOpsReview()). Each
                                                 part waiting, its line items verified first. --}}
                                            @php $reviewParts = $rfq->assignees->filter(fn ($assignee) => $rfq->partAwaitsSeniorOpsReview($assignee->pivot->part_number)); @endphp
                                            @forelse ($reviewParts as $reviewPart)
                                                <span class="d-inline-flex align-items-center gap-1" data-review-part="{{ $reviewPart->pivot->part_number }}">
                                                    @if ($rfq->isSplit())
                                                        <span class="small text-muted-soft">P{{ $reviewPart->pivot->part_number }}</span>
                                                    @endif
                                                    @include('admin.rfqs._senior_ops_approve_button', ['rfq' => $rfq, 'approvePart' => $reviewPart->pivot->part_number])
                                                    <button type="button" class="btn btn-sm btn-outline-danger js-reject-rfq"
                                                            data-bs-toggle="modal" data-bs-target="#rejectRfqModal"
                                                            data-action="{{ route('admin.rfqs.reject-senior-ops', $rfq) }}"
                                                            data-rfq-id="{{ $rfq->id }}"
                                                            data-part="{{ $reviewPart->pivot->part_number }}"
                                                            data-label="{{ $rfq->partNumberLabel($reviewPart->pivot->part_number) }}">
                                                        <i class="bi bi-arrow-counterclockwise"></i> Reject
                                                    </button>
                                                </span>
                                            @empty
                                                @include('admin.rfqs._senior_ops_approve_button', ['rfq' => $rfq, 'approvePart' => null])
                                                <button type="button" class="btn btn-sm btn-outline-danger js-reject-rfq"
                                                        data-bs-toggle="modal" data-bs-target="#rejectRfqModal"
                                                        data-action="{{ route('admin.rfqs.reject-senior-ops', $rfq) }}"
                                                        data-rfq-id="{{ $rfq->id }}">
                                                    <i class="bi bi-arrow-counterclockwise"></i> Reject
                                                </button>
                                            @endforelse
                                        @endif
                                    @endcan
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="text-center text-muted-soft py-4">
                                    @if ($onRejectedPage)
                                        Nothing's been rejected back to Senior Operations.
                                    @else
                                        Nothing's been sent back to Senior Operations.
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @elseif ($scopedToBdReturns)
            {{-- Business Development's Returns page — RFQs Senior
                 Operations' second review, the Head of Business
                 Development, or the General Manager has sent all the way
                 back to them, with the reason. Whole-RFQ, not per-part: a
                 return to Business Development isn't a per-part state the
                 way approvals are (see Rfq::rejectToStage() and its
                 'business_development' target). Fix it right here — Edit
                 (subject/description/priority/etc.) is live for them on a
                 row here (see Rfq::isReturnedToBusinessDevelopment(),
                 RfqController::update()). No Assign Sourcing: re-assigning
                 it is Senior Operations' job, from their Returns page
                 (see RfqController::assign()). A row that's bounced
                 back more than once says so. Saving an Edit fixes it and
                 takes it off this list (Rfq::resolveBusinessDevelopmentReturn());
                 so does it being carried past Senior Operations' review. See
                 RfqController::index() ($scopedToBdReturns). What a reviewer
                 rejected back is on their Rejected page ($onRejectedPage)
                 instead, laid out the same; Returns keeps Senior Operations'
                 Get Details Again. --}}
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th>WC Number</th>
                            <th>RFQ Number</th>
                            <th>Subject</th>
                            <th>Priority</th>
                            <th>{{ $onRejectedPage ? 'Rejected At' : 'Returned At' }}</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rfqs as $rfq)
                            <tr>
                                <td class="fw-semibold">{{ $rfq->wc_number }}</td>
                                <td class="text-nowrap">{{ $rfq->rfq_number }}</td>
                                <td>
                                    {{ $rfq->subject }}
                                    @if ($rfq->bd_return_count > 1)
                                        <span class="badge badge-soft-danger" title="Sent back to Business Development {{ \App\Models\Rfq::ordinal($rfq->bd_return_count) }} time">
                                            {{ \App\Models\Rfq::ordinal($rfq->bd_return_count) }} time
                                        </span>
                                    @endif
                                    <div class="rfq-list-subnote rfq-list-subnote-returned">
                                        <i class="bi bi-arrow-counterclockwise"></i>
                                        {{ $onRejectedPage ? 'Rejected' : ($rfq->wasReturnedNotRejected() ? 'Returned' : 'Sent back') }} by {{ \App\Models\Rfq::stageLabel($rfq->reject_from_stage) }}{{ $rfq->rejectedBy ? ' ('.$rfq->rejectedBy->name.')' : '' }}: {{ $rfq->reject_reason }}
                                    </div>
                                    @if ($rfq->latestRejection)
                                        @include('admin.rfqs._comment_attachments', ['comment' => $rfq->latestRejection])
                                    @endif
                                </td>
                                <td><span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span></td>
                                <td class="text-muted-soft">{{ $rfq->rejected_at?->toBusinessTimezone()->format('M d, Y g:i A') ?? '—' }}</td>
                                <td class="text-end text-nowrap">
                                    <a href="{{ route('admin.rfqs.show', $rfq) }}?status=Pending" class="btn btn-sm btn-outline-secondary" title="View details">
                                        <i class="bi bi-eye"></i>
                                    </a>
                                    {{-- Straight back to the reviewer who sent it, skipping the steps between. --}}
                                    @php $bdForwardBack = $rfq->openReturnsTo('business_development'); @endphp
                                    @foreach ($bdForwardBack as $returnsFrom)
                                        @include('admin.rfqs._forward_back_button', ['rfq' => $rfq, 'returns' => $returnsFrom, 'part' => null])
                                    @endforeach
                                    @if ($rfq->canBeEditedBy(auth()->user()))
                                        <button type="button" class="btn btn-sm btn-outline-secondary js-edit-rfq"
                                                @if ($bdForwardBack->count() === 1) data-forward-back="{{ \App\Models\Rfq::stageLabel($bdForwardBack->keys()->first()) }}" @endif
                                                data-bs-toggle="modal" data-bs-target="#editRfqModal"
                                                data-action="{{ route('admin.rfqs.update', $rfq) }}"
                                                data-id="{{ $rfq->id }}"
                                                data-wc-number="{{ $rfq->wc_number }}"
                                                data-rfq-number="{{ $rfq->rfq_number }}"
                                                data-priority-level="{{ $rfq->priority_level }}"
                                                data-number-of-items="{{ $rfq->number_of_items }}"
                                                data-status="{{ $rfq->status }}"
                                                data-subject="{{ $rfq->subject }}"
                                                data-description="{{ $rfq->description }}"
                                                title="Edit">
                                            <i class="bi bi-pencil"></i>
                                        </button>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-center text-muted-soft py-4">
                                    @if ($onRejectedPage)
                                        Nothing's been rejected back to Business Development.
                                    @else
                                        Nothing's been sent back to Business Development.
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @elseif ($scopedToBdClosing)
            {{-- Business Development's closing queue — one row per part the
                 General Manager has approved, each as it comes rather than once
                 the whole RFQ has been, ready to send to the client and close.
                 Closing a part is on its own and puts it in Closed RFQs; the RFQ
                 itself closes once every part has been. An RFQ kept whole is one
                 row. No Sourcing names: Business Development doesn't see who
                 holds a part. Whose RFQ it is — the marketing (Business
                 Development) person who created it — for anyone who sees more
                 than their own (Admin's view of the page). See
                 RfqController::index() ($scopedToBdClosing), Rfq::closePart(). --}}
            @php $showsMarketing = ! auth()->user()->seesOnlyOwnRfqs(); @endphp
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th>WC Number</th>
                            <th>RFQ Number</th>
                            <th>Subject</th>
                            <th>Priority</th>
                            <th>Approved by GM</th>
                            @if ($showsMarketing)
                                <th>Marketing (BD)</th>
                            @endif
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rfqs as $rfq)
                            @php $readyParts = $rfq->assignees->filter(fn ($assignee) => $assignee->pivot->isAwaitingBdClosing() && ! $assignee->pivot->isStopped()); @endphp
                            @foreach ($readyParts as $assignee)
                                @php $partLabel = $rfq->partNumberLabel($assignee->pivot->part_number); @endphp
                                <tr>
                                    <td class="fw-semibold">{{ $rfq->wc_number }}</td>
                                    <td class="text-nowrap">{{ $partLabel }}</td>
                                    <td>{{ $rfq->subject }}</td>
                                    <td><span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span></td>
                                    <td class="text-muted-soft">
                                        {{ $assignee->pivot->gm_approved_at->toBusinessTimezone()->format('M d, Y g:i A') }}
                                        @if ($gmNames->has($assignee->pivot->gm_approved_by))
                                            <div class="text-muted-soft small">by {{ $gmNames->get($assignee->pivot->gm_approved_by) }}</div>
                                        @endif
                                    </td>
                                    @if ($showsMarketing)
                                        <td data-marketing>@include('admin.rfqs._marketing_person', ['rfq' => $rfq])</td>
                                    @endif
                                    <td class="text-end text-nowrap">
                                        <a href="{{ $rfq->detailsUrl($assignee->pivot->part_number, 'Pending') }}" class="btn btn-sm btn-outline-secondary" title="View details">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        {{-- Only this one part — see RfqController::closePart(). Asks
                                             for the quotation number first (_close_modal). --}}
                                        @include('admin.rfqs._close_button', [
                                            'rfq' => $rfq,
                                            'part' => $assignee->pivot->part_number,
                                            'label' => $partLabel,
                                            'hint' => 'It moves into Closed RFQs.'.($rfq->isSplit() ? ' The RFQ closes once every part is closed.' : ''),
                                        ])
                                        <button type="button" class="btn btn-sm btn-outline-danger js-reject-rfq"
                                                data-bs-toggle="modal" data-bs-target="#rejectRfqModal"
                                                data-action="{{ route($rejectRouteName, $rfq) }}"
                                                data-rfq-id="{{ $rfq->id }}"
                                                data-part="{{ $assignee->pivot->part_number }}"
                                                data-label="{{ $partLabel }}">
                                            <i class="bi bi-arrow-counterclockwise"></i> Reject
                                        </button>
                                    </td>
                                </tr>
                            @endforeach
                            @if ($readyParts->isEmpty())
                                {{-- At its closing stage with no part of its own to list: the RFQ
                                     as a whole. --}}
                                <tr>
                                    <td class="fw-semibold">{{ $rfq->wc_number }}</td>
                                    <td class="text-nowrap">{{ $rfq->rfq_number }}</td>
                                    <td>{{ $rfq->subject }}</td>
                                    <td><span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span></td>
                                    <td class="text-muted-soft">
                                        {{ $rfq->gm_approved_at?->toBusinessTimezone()->format('M d, Y g:i A') ?? '—' }}
                                        @if ($rfq->gmApprovedBy)
                                            <div class="text-muted-soft small">by {{ $rfq->gmApprovedBy->name }}</div>
                                        @endif
                                    </td>
                                    @if ($showsMarketing)
                                        <td data-marketing>@include('admin.rfqs._marketing_person', ['rfq' => $rfq])</td>
                                    @endif
                                    <td class="text-end text-nowrap">
                                        <a href="{{ route('admin.rfqs.show', $rfq) }}?status=Pending" class="btn btn-sm btn-outline-secondary" title="View details">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        @include('admin.rfqs._close_button', [
                                            'rfq' => $rfq,
                                            'part' => null,
                                            'label' => $rfq->rfq_number,
                                            'hint' => 'It moves out of Pending into Closed RFQs.',
                                        ])
                                        <button type="button" class="btn btn-sm btn-outline-danger js-reject-rfq"
                                                data-bs-toggle="modal" data-bs-target="#rejectRfqModal"
                                                data-action="{{ route($rejectRouteName, $rfq) }}"
                                                data-rfq-id="{{ $rfq->id }}">
                                            <i class="bi bi-arrow-counterclockwise"></i> Reject
                                        </button>
                                    </td>
                                </tr>
                            @endif
                        @empty
                            <tr>
                                <td colspan="{{ $showsMarketing ? 7 : 6 }}" class="text-center text-muted-soft py-4">
                                    Nothing's ready to close right now.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @elseif ($scopedToMe)
            {{-- Sourcing's own queue — their own split RFQ number and when they
                 were assigned, rather than the fuller workflow view everyone
                 else gets — in three tabs: Pending for Sourcing, what's theirs
                 to complete or finalize; With Data Entry, their parts assigned
                 to Data Entry and not yet sent back to finalize; and Finalized,
                 the parts they've finalized, on their way through the reviews.
                 Each counts its parts, and the tab is kept in the address (?tab=).
                 See RfqController::index() ($sourcingTab). Admin's view of
                 Sourcing's page (_sourcing_overview) has just the one. --}}
            @php
                $ownSourcingTabs = $sourcingCounts !== null;
                $onWithDataEntry = $sourcingTab === 'with-data-entry';
                $onFinalized = $sourcingTab === 'finalized';
                $onPending = ! $onWithDataEntry && ! $onFinalized;
            @endphp
            @if ($ownSourcingTabs)
                <ul class="nav nav-pills rfq-view-toggle m-3 mb-0" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link {{ $onPending ? 'active' : '' }}" data-bs-toggle="pill" data-bs-target="#rfq-sourcing-todo" data-de-tab="todo" data-tab-default type="button" role="tab" aria-selected="{{ $onPending ? 'true' : 'false' }}">
                            <i class="bi bi-list-check"></i> Pending for Sourcing <span class="rfq-tab-count">{{ $sourcingCounts['todo'] }}</span>
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link {{ $onWithDataEntry ? 'active' : '' }}" data-bs-toggle="pill" data-bs-target="#rfq-sourcing-with-de" data-de-tab="with-data-entry" type="button" role="tab" aria-selected="{{ $onWithDataEntry ? 'true' : 'false' }}">
                            <i class="bi bi-keyboard"></i> With Data Entry <span class="rfq-tab-count">{{ $sourcingCounts['with_data_entry'] }}</span>
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link {{ $onFinalized ? 'active' : '' }}" data-bs-toggle="pill" data-bs-target="#rfq-sourcing-finalized" data-de-tab="finalized" type="button" role="tab" aria-selected="{{ $onFinalized ? 'true' : 'false' }}">
                            <i class="bi bi-check2-all"></i> Finalized <span class="rfq-tab-count">{{ $sourcingCounts['finalized'] }}</span>
                        </button>
                    </li>
                </ul>

                <div class="tab-content">
                <div class="tab-pane fade {{ $onPending ? 'show active' : '' }}" id="rfq-sourcing-todo" role="tabpanel">
            @endif
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th>WC Number</th>
                            <th>RFQ Number</th>
                            <th>Subject</th>
                            <th>Priority</th>
                            <th title="Working time left to mark it complete — see Settings → Sourcing Targets">Time left</th>
                            <th>Assigned At</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rfqs as $rfq)
                            {{-- One row per part assigned to me — someone holding
                                 several parts of a split RFQ sees each one on its
                                 own, with its own part number and its own Mark
                                 Complete — and, once Data Entry has sent it to
                                 finalize, its own Finalize. --}}
                            @foreach ($rfq->assignees->where('id', auth()->id()) as $myAssignment)
                                @php
                                    $myPart = $myAssignment->pivot->part_number;
                                    $iHaveCompletedMyPart = $myAssignment->pivot->completed_at !== null;
                                @endphp
                                {{-- Sent back by Data Entry: that's on the Returns list, not here.
                                     Assigned to Data Entry: off the list till it's sent back to
                                     finalize. Stopped on its own: on nobody's list. --}}
                                @continue(! $iHaveCompletedMyPart && $myAssignment->pivot->returned_at !== null)
                                @continue($iHaveCompletedMyPart && ! $myAssignment->pivot->isAwaitingFinalize())
                                @continue($myAssignment->pivot->isStopped())
                                {{-- Clicking the row (but not the Mark Complete button) opens
                                     the same quick-detail modal Data Entry uses (description,
                                     status, comments scoped to you) — see admin.js, which
                                     already skips nested buttons/forms. --}}
                                <tr class="js-de-sourcing-row" data-bs-target="#rfq-detail-modal-{{ $rfq->id }}-p{{ $myPart }}" role="button" tabindex="0">
                                    <td class="fw-semibold">{{ $rfq->wc_number }}</td>
                                    <td class="text-nowrap">{{ $rfq->partNumberLabel($myPart) }}</td>
                                    <td>
                                        {{ $rfq->subject }}
                                        @if ($myAssignment->pivot->isAwaitingFinalize())
                                            {{-- Data Entry's Send to Finalize — theirs to finalize now. --}}
                                            <div class="rfq-list-subnote">
                                                <i class="bi bi-send-check"></i>
                                                Sent to finalize by Data Entry
                                            </div>
                                            @if ($myAssignment->pivot->lineItemsDiscrepancyLabel())
                                                <div class="rfq-list-subnote text-danger">
                                                    <i class="bi bi-exclamation-diamond"></i>
                                                    {{ trans_choice('1 line item added|:count line items added', $myAssignment->pivot->data_entry_entries, ['count' => number_format($myAssignment->pivot->data_entry_entries)]) }}, {{ $myAssignment->pivot->lineItemsDiscrepancyLabel() }}
                                                </div>
                                            @endif
                                        @endif
                                        {{-- Why they said it's still pending — what hovering its
                                             Pending status shows (_pending_reason_badge). --}}
                                        @if ($myAssignment->pivot->pendingReason())
                                            <div class="rfq-list-subnote rfq-list-subnote-pending" data-pending-reason-note>
                                                <i class="bi bi-hourglass-split"></i>
                                                Pending: {{ $myAssignment->pivot->pendingReason() }}
                                                · {{ $myAssignment->pivot->pending_reason_at?->toBusinessTimezone()->format('M d, g:i A') }}
                                            </div>
                                        @endif
                                    </td>
                                    <td><span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span></td>
                                    <td class="text-nowrap">
                                        {{-- Counts down this round's working time against its
                                             priority's target, ticking in admin.js — paused
                                             outside working hours: Sourcing's while it's theirs to
                                             complete, Finalize's once Data Entry has sent it back
                                             to finalize. --}}
                                        @php
                                            $countdown = $iHaveCompletedMyPart ? $rfq->finalizeCountdown($myPart) : $rfq->sourcingCountdown($myPart);
                                            $countdownTitle = $iHaveCompletedMyPart ? "Working time left to finalize it · {$rfq->priority_level}'s Finalize target" : 'Working time left to mark it complete';
                                        @endphp
                                        @if ($countdown)
                                            @include('admin.rfqs._countdown_badge', ['countdown' => $countdown, 'title' => $countdownTitle, 'workerId' => auth()->id()])
                                        @else
                                            <span class="text-muted-soft">—</span>
                                        @endif
                                    </td>
                                    <td class="text-muted-soft">{{ $myAssignment->pivot->created_at?->toBusinessTimezone()->format('M d, Y g:i A') ?? '—' }}</td>
                                    <td class="text-end">
                                        {{-- The buttons wrap, not their words, so Finalize stays in view. --}}
                                        <div class="d-flex flex-wrap justify-content-end gap-1 text-nowrap">
                                            {{-- Why it's still pending (_pending_reason_modal). --}}
                                            @if ($rfq->canGivePendingReason(auth()->user(), $myPart))
                                                @include('admin.rfqs._pending_reason_button', ['rfq' => $rfq, 'part' => $myPart, 'label' => 'Pending reason'])
                                            @endif
                                            @if (! $iHaveCompletedMyPart)
                                                @if (auth()->user()->canSendSourcingPartsBackToSeniorOps())
                                                    @include('admin.rfqs._complete_button', ['rfq' => $rfq, 'part' => $myPart, 'kind' => 'sourcing_to_ops'])
                                                @endif
                                                @include('admin.rfqs._complete_button', ['rfq' => $rfq, 'part' => $myPart])
                                            @elseif ($rfq->partAwaitsFinalize($myPart))
                                                @include('admin.rfqs._finalize_actions', ['rfq' => $rfq, 'part' => $myPart])
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        @empty
                            <tr>
                                <td colspan="7" class="text-center text-muted-soft py-4">
                                    Nothing pending for you right now — what you've assigned to Data Entry is on the next tab.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if ($ownSourcingTabs)
                    @if ($rfqs->hasPages())
                        <div class="card-footer bg-white">
                            {{ $rfqs->links() }}
                        </div>
                    @endif
                </div>

                {{-- Their parts with Data Entry: whom they gave it to, and whether
                     Data Entry has started on it (not who did — that's Data Entry's). --}}
                <div class="tab-pane fade {{ $onWithDataEntry ? 'show active' : '' }}" id="rfq-sourcing-with-de" role="tabpanel">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead>
                                <tr>
                                    <th>WC Number</th>
                                    <th>RFQ Number</th>
                                    <th>Subject</th>
                                    <th>Priority</th>
                                    <th>Data Entry</th>
                                    <th>Assigned At</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($withDataEntryRfqs as $rfq)
                                    @foreach ($rfq->assignees->where('id', auth()->id()) as $myAssignment)
                                        @php $handedOver = $myAssignment->pivot; @endphp
                                        @continue($handedOver->isStopped() || $handedOver->completed_at === null || $handedOver->data_entry_completed_at !== null)
                                        <tr>
                                            <td class="fw-semibold">{{ $rfq->wc_number }}</td>
                                            <td class="text-nowrap">{{ $rfq->partNumberLabel($handedOver->part_number) }}</td>
                                            <td>
                                                {{ $rfq->subject }}
                                                @if ($handedOver->line_items_to_add)
                                                    <div class="rfq-list-subnote">
                                                        <i class="bi bi-list-ol"></i>
                                                        {{ trans_choice('1 line item to add|:count line items to add', $handedOver->line_items_to_add, ['count' => number_format($handedOver->line_items_to_add)]) }}
                                                    </div>
                                                @endif
                                            </td>
                                            <td><span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span></td>
                                            <td>
                                                @if ($handedOver->isDataEntryPaused())
                                                    <span class="running-pill is-on-pause"><i class="bi bi-pause-fill"></i><span class="running-pill-label">Paused</span></span>
                                                @elseif ($handedOver->hasDataEntryStarted())
                                                    <span class="running-pill"><span class="running-dot"></span><span class="running-pill-label">In progress</span></span>
                                                @else
                                                    <span class="badge badge-soft-secondary">Not started yet</span>
                                                @endif
                                                <div class="rfq-list-subnote">
                                                    <i class="bi bi-person"></i>
                                                    {{ $handedOver->dataEntryAssignee?->name ? 'Assigned to '.$handedOver->dataEntryAssignee->name : 'Anyone in Data Entry' }}
                                                </div>
                                            </td>
                                            <td class="text-muted-soft">{{ $handedOver->completed_at->toBusinessTimezone()->format('M d, Y g:i A') }}</td>
                                            <td class="text-end">
                                                <a href="{{ $rfq->detailsUrl($myAssignment->pivot->part_number, 'Pending') }}" class="btn btn-sm btn-outline-secondary" title="View details">
                                                    <i class="bi bi-eye"></i>
                                                </a>
                                            </td>
                                        </tr>
                                    @endforeach
                                @empty
                                    <tr>
                                        <td colspan="7" class="text-center text-muted-soft py-4">
                                            Nothing with Data Entry — what you assign to them shows here till it's sent back to finalize.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    @if ($withDataEntryRfqs->hasPages())
                        <div class="card-footer bg-white">
                            {{ $withDataEntryRfqs->links() }}
                        </div>
                    @endif
                </div>

                {{-- The parts they've finalized: where each is now in the reviews
                     (RfqAssignment::stageAfterFinalize()), till the RFQ's closed. --}}
                <div class="tab-pane fade {{ $onFinalized ? 'show active' : '' }}" id="rfq-sourcing-finalized" role="tabpanel">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead>
                                <tr>
                                    <th>WC Number</th>
                                    <th>RFQ Number</th>
                                    <th>Subject</th>
                                    <th>Priority</th>
                                    <th>Where it is now</th>
                                    <th>Finalized At</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($finalizedRfqs as $rfq)
                                    @foreach ($rfq->assignees->where('id', auth()->id()) as $myAssignment)
                                        @php $finalized = $myAssignment->pivot; @endphp
                                        @continue($finalized->isStopped() || $finalized->finalized_at === null)
                                        @php [$stageLabel, $stageTone] = $finalized->stageAfterFinalize(); @endphp
                                        <tr>
                                            <td class="fw-semibold">{{ $rfq->wc_number }}</td>
                                            <td class="text-nowrap">{{ $rfq->partNumberLabel($finalized->part_number) }}</td>
                                            <td>{{ $rfq->subject }}</td>
                                            <td><span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span></td>
                                            <td><span class="badge badge-soft-{{ $stageTone }}">{{ $stageLabel }}</span></td>
                                            <td class="text-muted-soft">{{ $finalized->finalized_at->toBusinessTimezone()->format('M d, Y g:i A') }}</td>
                                            <td class="text-end">
                                                <a href="{{ $rfq->detailsUrl($myAssignment->pivot->part_number, 'Pending') }}" class="btn btn-sm btn-outline-secondary" title="View details">
                                                    <i class="bi bi-eye"></i>
                                                </a>
                                            </td>
                                        </tr>
                                    @endforeach
                                @empty
                                    <tr>
                                        <td colspan="7" class="text-center text-muted-soft py-4">
                                            Nothing finalized yet — parts show here once you finalize them, till their RFQ's closed.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    @if ($finalizedRfqs->hasPages())
                        <div class="card-footer bg-white">
                            {{ $finalizedRfqs->links() }}
                        </div>
                    @endif
                </div>
                </div>
            @endif

            {{-- What the countdowns above tick against — see admin.js. --}}
            @if ($countdownSchedule)
                <script type="application/json" id="countdown-schedule">{!! json_encode($countdownSchedule) !!}</script>
            @endif

            @foreach ($rfqs as $rfq)
                @foreach ($rfq->assignees->where('id', auth()->id()) as $myAssignment)
                    @continue($myAssignment->pivot->completed_at === null && $myAssignment->pivot->returned_at !== null)
                    @continue($myAssignment->pivot->isStopped())
                    @include('admin.rfqs._rfq_detail_modal', ['rfq' => $rfq, 'assignee' => $myAssignment])
                @endforeach
            @endforeach
        @elseif ($scopedToUnassigned)
            {{-- Operations gets a choice of two tabs on their own scoped
                 "Pending RFQs": their actionable backlog (nobody's
                 assigned to Sourcing yet), and a reference view of what's
                 already routed but still Pending overall. --}}
            @php
                // Filters narrow both tabs, and what they left is what the
                // counts on the tabs show; clearing them keeps the search, the
                // tab and (for Admin) the role page.
                $opsClearUrl = route('admin.rfqs.index', array_filter([
                    'status' => 'Pending',
                    'role' => $lensRole ? \Illuminate\Support\Str::slug($lensRole) : null,
                    'search' => $search !== '' ? $search : null,
                    'tab' => $opsFilters['tab'],
                ]));
                $opsNarrowed = $opsFilters['count'] > 0 || $search !== '';
                $opsOnAssigned = $opsFilters['tab'] === 'assigned';
            @endphp

            @include('admin.rfqs._ops_filters')

            <ul class="nav nav-pills rfq-view-toggle m-3 mb-0" role="tablist">
                <li class="nav-item" role="presentation">
                    <button class="nav-link {{ $opsOnAssigned ? '' : 'active' }}" data-bs-toggle="pill" data-bs-target="#rfq-ops-unassigned" data-ops-tab="unassigned" type="button" role="tab" aria-selected="{{ $opsOnAssigned ? 'false' : 'true' }}">
                        <i class="bi bi-exclamation-circle"></i> Unassigned <span class="rfq-tab-count">{{ $rfqs->total() }}</span>
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link {{ $opsOnAssigned ? 'active' : '' }}" data-bs-toggle="pill" data-bs-target="#rfq-ops-assigned" data-ops-tab="assigned" type="button" role="tab" aria-selected="{{ $opsOnAssigned ? 'true' : 'false' }}">
                        <i class="bi bi-person-check"></i> Assigned <span class="rfq-tab-count">{{ $assignedRfqs->total() }}</span>
                    </button>
                </li>
            </ul>

            <div class="tab-content">
                <div class="tab-pane fade {{ $opsOnAssigned ? '' : 'show active' }}" id="rfq-ops-unassigned" role="tabpanel">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead>
                                <tr>
                                    <th>WC Number</th>
                                    <th>RFQ Number</th>
                                    <th>Priority</th>
                                    <th>Subject</th>
                                    <th>Created</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($rfqs as $rfq)
                                    @include('admin.rfqs._rfq_row', ['rfq' => $rfq, 'statusFilter' => $statusFilter, 'restrictAssignment' => $restrictAssignment, 'canSeeAssignOperationsButton' => $canSeeAssignOperationsButton, 'canSeeAssignButtons' => $canSeeAssignButtons, 'canRequestDetails' => true, 'showNote' => true])
                                @empty
                                    <tr>
                                        <td colspan="6" class="text-center text-muted-soft py-4">
                                            @if ($opsNarrowed)
                                                No RFQs match{{ $opsFilters['count'] > 0 ? ' these filters' : ' that search' }}.
                                                @if ($opsFilters['count'] > 0)
                                                    <a href="{{ $opsClearUrl }}" class="fw-semibold">Clear filters</a>
                                                @endif
                                            @else
                                                Nothing's waiting on Sourcing assignment — you're all caught up.
                                            @endif
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    @if ($rfqs->hasPages())
                        <div class="card-footer bg-white">
                            {{ $rfqs->links() }}
                        </div>
                    @endif
                </div>

                <div class="tab-pane fade {{ $opsOnAssigned ? 'show active' : '' }}" id="rfq-ops-assigned" role="tabpanel">
                    {{-- Each RFQ is a group of its own: its row, then a line per part
                         with who's got it and how it's going (_rfq_parts). --}}
                    @if ($assignedRfqs->isNotEmpty())
                        <div class="rfq-groups-toolbar">
                            <button type="button" class="btn btn-sm btn-outline-secondary js-toggle-all-parts">
                                <i class="bi bi-arrows-collapse"></i> <span>Collapse all</span>
                            </button>
                        </div>
                    @endif
                    <div class="table-responsive">
                        <table class="table mb-0 rfq-groups">
                            <thead>
                                <tr>
                                    <th>WC Number</th>
                                    <th>RFQ Number</th>
                                    <th>Priority</th>
                                    <th>Subject</th>
                                    <th>Created</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            @forelse ($assignedRfqs as $rfq)
                                <tbody class="rfq-group" data-rfq-id="{{ $rfq->id }}">
                                    @include('admin.rfqs._rfq_row', ['rfq' => $rfq, 'statusFilter' => $statusFilter, 'restrictAssignment' => $restrictAssignment, 'canSeeAssignOperationsButton' => $canSeeAssignOperationsButton, 'canSeeAssignButtons' => $canSeeAssignButtons, 'groupedParts' => true])
                                    @include('admin.rfqs._rfq_parts', ['rfq' => $rfq, 'columns' => 6])
                                </tbody>
                            @empty
                                <tbody>
                                    <tr>
                                        <td colspan="6" class="text-center text-muted-soft py-4">
                                            @if ($opsNarrowed)
                                                No RFQs match{{ $opsFilters['count'] > 0 ? ' these filters' : ' that search' }}.
                                                @if ($opsFilters['count'] > 0)
                                                    <a href="{{ $opsClearUrl }}" class="fw-semibold">Clear filters</a>
                                                @endif
                                            @else
                                                Nothing's been assigned to Sourcing yet.
                                            @endif
                                        </td>
                                    </tr>
                                </tbody>
                            @endforelse
                        </table>
                    </div>

                    @if ($assignedRfqs->hasPages())
                        <div class="card-footer bg-white">
                            {{ $assignedRfqs->links() }}
                        </div>
                    @endif
                </div>
            </div>
        @else
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th>WC Number</th>
                            <th>RFQ Number</th>
                            <th>Priority</th>
                            @unless ($statusFilter)
                                <th>Status</th>
                            @endunless
                            <th>Subject</th>
                            {{-- Sourcing and Data Entry don't see who made or closed a closed RFQ, nor when. --}}
                            @php $hidesCreatedAndClosed = $statusFilter === 'Completed' && auth()->user()->seesOnlySourcingAndDataEntryTimeline(); @endphp
                            @unless ($hidesCreatedAndClosed)
                                <th>Created</th>
                            @endunless
                            @if ($statusFilter === 'Completed' && ! $hidesCreatedAndClosed)
                                <th>Closed</th>
                            @endif
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @php
                            $listColumns = ($statusFilter ? 6 : 7) + ($statusFilter === 'Completed' ? 1 : 0) - ($hidesCreatedAndClosed ? 2 : 0);
                            $lastGroupKey = null;
                        @endphp
                        @forelse ($rfqs as $rfq)
                            {{-- Grouped (?group=): a heading where each group starts, with how many it has in all. --}}
                            @if ($groupBy && $rfq->listGroupKey($groupBy) !== $lastGroupKey)
                                @php
                                    $lastGroupKey = $rfq->listGroupKey($groupBy);
                                    $groupTotal = (int) ($groupTotals[$lastGroupKey] ?? 0);
                                @endphp
                                <tr class="rfq-list-group">
                                    <td colspan="{{ $listColumns }}">
                                        @switch($groupBy)
                                            @case('priority')
                                                <span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span>
                                                @break
                                            @case('status')
                                                <span class="badge {{ $rfq->statusBadgeClass() }}">{{ $rfq->statusLabel() }}</span>
                                                @break
                                            @default
                                                <span class="rfq-list-group-name"><i class="bi bi-hash" aria-hidden="true"></i>{{ $lastGroupKey !== '' ? $lastGroupKey : 'No WC number' }}</span>
                                        @endswitch
                                        <span class="rfq-list-group-count">{{ $groupTotal }} {{ $groupTotal === 1 ? 'RFQ' : 'RFQs' }}</span>
                                    </td>
                                </tr>
                            @endif
                            @if ($statusFilter === 'Completed' && $rfq->isSplit() && $rfq->assignees->isNotEmpty())
                                {{-- A split shows on the Closed list part by part — each as
                                     Business Development closes it (see Rfq::closePart()). --}}
                                @include('admin.rfqs._closed_part_rows', ['rfq' => $rfq, 'bdClosedNames' => $bdClosedNames, 'onlyHeldBy' => $scopedToMyClosed ? auth()->id() : null, 'showCreatedAndClosed' => ! $hidesCreatedAndClosed])
                            @else
                                @include('admin.rfqs._rfq_row', ['rfq' => $rfq, 'statusFilter' => $statusFilter, 'restrictAssignment' => $restrictAssignment, 'canSeeAssignOperationsButton' => $canSeeAssignOperationsButton, 'canSeeAssignButtons' => $canSeeAssignButtons, 'showClosed' => $statusFilter === 'Completed' && ! $hidesCreatedAndClosed, 'showCreated' => ! $hidesCreatedAndClosed, 'showToFinalize' => ($allRfqsView['show'] ?? null) === 'not_finalized', 'targetStates' => $targetStates, 'finishedLate' => $finishedLate])
                            @endif
                        @empty
                            <tr>
                                <td colspan="{{ $listColumns }}" class="text-center text-muted-soft py-4">
                                    No {{ match (true) { (bool) $statusFilter => strtolower($statusFilter).' ', (bool) $allRfqsStatus => strtolower($allRfqsStatuses[$allRfqsStatus]).' ', default => '' } }}RFQs found.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @endif

        {{-- Data Entry's, Sourcing's and Operations' two tabs each render their own
             paginator scoped inside their own tab-pane (above) — a shared
             one down here would show $rfqs's page links even while a
             different paginator's tab is the active one. --}}
        @if (! $scopedToDataEntry && ! $scopedToUnassigned && ! $scopedToSeniorOpsReview && ! ($scopedToMe && $sourcingCounts !== null) && $rfqs->hasPages())
            <div class="card-footer bg-white">
                {{ $rfqs->links() }}
            </div>
        @endif
    </div>

    {{-- Add RFQ modal --}}
    <div class="modal fade" id="createRfqModal" tabindex="-1" aria-labelledby="createRfqModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content">
                <form method="POST" action="{{ route('admin.rfqs.store') }}">
                    @csrf
                    @include('admin.rfqs._redirect_fields')
                    <div class="modal-header">
                        <h5 class="modal-title" id="createRfqModalLabel">Add RFQ</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        @include('admin.rfqs._form', ['mode' => 'create', 'idPrefix' => 'create', 'priorities' => $priorities, 'nextRfqNumber' => $nextRfqNumber])
                        {{-- Admin can put the RFQ down as created by one of Business Development. --}}
                        <div class="mt-3">
                            @include('admin.rfqs._acting_as', ['role' => 'Business Development', 'id' => 'create-acting-as', 'label' => 'Created by'])
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Create RFQ</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    @include('admin.rfqs._edit_modal', ['statusFilter' => $statusFilter])
    @include('admin.rfqs._assign_modal', ['statusFilter' => $statusFilter])
    @include('admin.rfqs._assign_operations_modal', ['statusFilter' => $statusFilter])
    @if ($scopedToDataEntry || $scopedToMe || $scopedToReturns)
        @include('admin.rfqs._complete_modal')
        @include('admin.rfqs._finalize_modal')
    @endif
    @if ($scopedToDataEntry || $scopedToGmAssistant || $scopedToGmAssistantReturns)
        @include('admin.rfqs._pause_data_entry_modal')
    @endif
    @if ($rejectFromStage)
        @include('admin.rfqs._reject_modal', ['rejectTargetStages' => $rejectTargetStages, 'rejectRole' => $rejectRole])
    @endif

    @if ($seniorOpsReviewRfqs || $scopedToSeniorOpsReturns)
        @include('admin.rfqs._senior_ops_approve_modal')
    @endif
    @if ($scopedToHeadOfBdReview || $scopedToHeadOfBdReturns)
        @include('admin.rfqs._head_of_bd_approve_modal')
    @endif
    @if ($scopedToGmAssistant || $scopedToGmAssistantReturns)
        @include('admin.rfqs._gm_assistant_submit_modal')
    @endif
    @if ($scopedToBdClosing)
        @include('admin.rfqs._close_modal')
    @endif
    @if ($scopedToMe)
        @include('admin.rfqs._pending_reason_modal')
    @endif
    @if ($scopedToUnassigned || $scopedToSeniorOpsReturns)
        @include('admin.rfqs._request_details_modal')
    @endif
    @if ($scopedToUnassigned)
        @if (auth()->user()->canChangeRfqStatus())
            {{-- No RFQ of its own — not the list loop's last one either. --}}
            @include('admin.rfqs._status_modal', ['rfq' => null])
        @endif
        @if (auth()->user()->hasAnyRole(['HBDs Operations', 'Admin']))
            @include('admin.rfqs._reassign_modal', ['sourcingUsers' => $sourcingUsers])
        @endif
    @endif

    @if ($errors->create->any() || $errors->edit->any())
        @push('scripts')
            <script>
                document.addEventListener('DOMContentLoaded', function () {
                    var modalId = @json(old('rfq_id') ? 'editRfqModal' : 'createRfqModal');
                    var modalEl = document.getElementById(modalId);
                    if (modalEl) {
                        bootstrap.Modal.getOrCreateInstance(modalEl).show();
                    }
                });
            </script>
        @endpush
    @endif

    {{-- A failed reject submission — reopen the modal with its action
         pointed back at the same RFQ (the form's action is set by JS per
         row, so there's nothing server-side to fall back on otherwise). --}}
    @if ($rejectRouteName && $errors->reject->any() && old('reject_rfq_id'))
        @push('scripts')
            <script>
                document.addEventListener('DOMContentLoaded', function () {
                    var modalEl = document.getElementById('rejectRfqModal');
                    var form = document.getElementById('rejectRfqForm');
                    if (modalEl && form) {
                        form.action = @json(route($rejectRouteName, ['rfq' => old('reject_rfq_id')]));
                        bootstrap.Modal.getOrCreateInstance(modalEl).show();
                    }
                });
            </script>
        @endpush
    @endif

    {{-- Same idea, for a failed "Get Details Again" submission. --}}
    @if ($errors->requestDetails->any() && old('request_details_rfq_id'))
        @push('scripts')
            <script>
                document.addEventListener('DOMContentLoaded', function () {
                    var modalEl = document.getElementById('requestDetailsModal');
                    var form = document.getElementById('requestDetailsForm');
                    if (modalEl && form) {
                        form.action = @json(route('admin.rfqs.request-details', ['rfq' => old('request_details_rfq_id')]));
                        bootstrap.Modal.getOrCreateInstance(modalEl).show();
                    }
                });
            </script>
        @endpush
    @endif
@endsection
