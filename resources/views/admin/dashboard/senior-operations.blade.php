{{--
    Senior Operations' dashboard — where every RFQ stands
    (DashboardController::seniorOperationsOverview()): a card for each
    status — pending, overdue, due soon, on hold, cancelled, closed — each
    opening All RFQs with that Status filter (?state=, Rfq::STATUS_FILTERS),
    counted as the list counts them; every task someone's on right now,
    overdue first, against its target, as on Admin's (_ongoing_tasks); the
    RFQs created over time; the latest RFQs, marked Overdue or Due soon
    where a task is; and their alerts.

    Above them, while any wait, Sourcing's requests for more RFQs
    (RfqRequestController), for those who answer them.

    Expects: $overview, $rfqActivity, $recentRfqs, $notifications.
--}}
@extends('layouts.app')

@section('title', 'Dashboard')

@section('content')
    @include('admin.dashboard._header', ['subtitle' => "Where every RFQ stands — what's pending, what's past its target, and what's stopped or closed."])

    @if (auth()->user()->canAnswerRfqRequests() && ($rfqRequestsWaiting = \App\Models\RfqRequest::waitingCount()) > 0)
        <div class="alert alert-warning d-flex flex-wrap align-items-center justify-content-between gap-2" data-rfq-requests-waiting>
            <span><i class="bi bi-inbox"></i> {{ trans_choice('1 request for more RFQs from Sourcing is|:count requests for more RFQs from Sourcing are', $rfqRequestsWaiting, ['count' => $rfqRequestsWaiting]) }} waiting for your answer.</span>
            <a href="{{ route('admin.rfq-requests.index') }}#waiting" class="btn btn-sm btn-primary">Review requests</a>
        </div>
    @endif

    {{-- Every RFQ by status, each card leading to the RFQs it counted. --}}
    <div class="row g-3 mb-4" id="rfq-statuses">
        @foreach ($overview['statuses'] as $card)
            <div class="col-6 col-md-4 col-xxl-2">
                <a href="{{ $card['url'] }}" class="stat-card-link" data-status-card="{{ $card['key'] }}">
                    <div class="stat-card kpi-card">
                        <div class="kpi-card-head">
                            <span class="stat-label">{{ $card['label'] }}</span>
                            <span class="stat-icon {{ $card['tone'] ? 'stat-icon-'.$card['tone'] : '' }}"><i class="bi {{ $card['icon'] }}"></i></span>
                        </div>
                        <div class="stat-value">{{ $card['value'] }}</div>
                        <div class="stat-caption {{ $card['alert'] ? 'text-danger fw-semibold' : '' }}">{{ $card['caption'] }}</div>
                    </div>
                </a>
            </div>
        @endforeach
    </div>

    {{-- What's running now, overdue first — the whole width, so every column shows. --}}
    @include('admin.dashboard._ongoing_tasks', ['ongoing' => $overview['ongoing']])

    <div class="row g-3">
        <div class="col-lg-8">
            @include('admin.dashboard._activity')
            @include('admin.dashboard._recent_rfqs', ['targetStates' => $overview['targetStates']])
        </div>

        <div class="col-lg-4">
            @include('admin.dashboard._notifications')
        </div>
    </div>
@endsection

@push('scripts')
    <script src="https://cdn.jsdelivr.net/npm/echarts@5.5.1/dist/echarts.min.js"></script>
    <script src="{{ asset('js/rfq-chart.js') }}?v={{ filemtime(public_path('js/rfq-chart.js')) }}"></script>
@endpush
