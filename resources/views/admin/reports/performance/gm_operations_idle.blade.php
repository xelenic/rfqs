{{--
    GMs Operations' idle time report (see Admin\PerformanceReportController::
    gmOperationsIdle(), App\PerformanceReports::gmOperationsIdleTime()): each
    person's working time, the part of it they had a part started, and the
    rest — idle, and how much of that had parts waiting — by day, week or month over the dates picked,
    and which RFQs waited while they were idle. A single day also lists its
    stretches, worked and idle, in order. For Admin, the General Manager and
    HR Executive (User::canViewGmOperationsIdle()).

    Clicking a row's idle time, or its idle with work waiting, or an RFQ's
    idle while it waited, opens #idleBreakdownModal: how it's worked out
    (gmOperationsIdleBreakdown(), _idle_breakdown, _idle_waiting_breakdown,
    _idle_rfq_wait).

    Expects: $report (rows, people, total, timelines, waited), $everyone, $chosen,
    $from, $to, $by, $operationsName (what the role is called now).
--}}
@extends('layouts.app')

@section('title', 'Idle Time Report')

@section('content')
    @include('admin.reports.performance._nav')

    @php
        $dayLabel = fn (string $day) => \Carbon\CarbonImmutable::parse($day)->format('M d, Y');
        $duration = fn (int $seconds) => \App\Models\Setting::durationLabel($seconds);
        $rate = fn (?float $rate) => $rate === null ? '—' : number_format($rate, 2).'%';
        $periodLabel = fn (array $row) => match ($by) {
            'month' => \Carbon\CarbonImmutable::parse($row['from'])->format('F Y'),
            'week' => $row['from'] === $row['to'] ? $dayLabel($row['from']) : \Carbon\CarbonImmutable::parse($row['from'])->format('M d').' – '.$dayLabel($row['to']),
            default => \Carbon\CarbonImmutable::parse($row['from'])->format('D, M d, Y'),
        };
        $total = $report['total'];
        $manyPeople = $report['people']->count() > 1;
        // A summary card's popup: everyone the report covers, over its dates (up to a year).
        $cardBreakdown = $report['people']->isNotEmpty() && \Carbon\CarbonImmutable::parse($from)->diffInDays(\Carbon\CarbonImmutable::parse($to)) < \App\Http\Controllers\Admin\PerformanceReportController::IDLE_BREAKDOWN_DAYS
            ? fn (string $show) => route('admin.reports.gm-operations-idle.breakdown', ($manyPeople ? ['people' => $report['people']->map(fn (array $person) => $person['user']->id)->values()->all()] : ['user' => $report['people']->first()['user']->id]) + ['from' => $from, 'to' => $to] + ($show === 'waiting' ? ['show' => 'waiting'] : []))
            : null;
        $waitedPending = $report['waited']->filter(fn (array $waited) => $waited['rfq']?->status === 'Pending')->pluck('rfq.id')->unique()->count();
        $rfqLink = function (?\App\Models\Rfq $rfq, int $part, string $label): string {
            if ($rfq === null) {
                return '<span class="text-muted-soft">'.e($label).'</span>';
            }

            return auth()->user()->can('rfqs.view')
                ? '<a href="'.e($rfq->detailsUrl($part)).'" class="fw-semibold">'.e($label).'</a>'
                : '<span class="fw-semibold">'.e($label).'</span>';
        };
    @endphp

    <div class="card mb-3">
        <form method="GET" action="{{ route('admin.reports.gm-operations-idle') }}" class="ops-filters report-filters">
            <input type="hidden" name="by" value="{{ $by }}">
            <div class="ops-filters-head">
                <span class="ops-filters-title"><i class="bi bi-funnel"></i> {{ $operationsName }} idle time</span>
                @if (request()->hasAny(['people', 'from', 'to', 'by']))
                    <a href="{{ route('admin.reports.gm-operations-idle') }}" class="ops-filters-clear"><i class="bi bi-x-circle"></i> Clear filters</a>
                @endif
            </div>
            @include('admin.reports.performance._people_filter', ['role' => $operationsName])
            @include('admin.reports.performance._day_range')
            <div class="ops-filter-row">
                <span class="ops-filter-label">Show by</span>
                <div class="d-flex flex-wrap gap-1">
                    @foreach (\App\PerformanceReports::IDLE_GROUPINGS as $grouping => $groupingLabel)
                        <a href="{{ request()->fullUrlWithQuery(['by' => $grouping]) }}"
                           @class(['btn btn-sm', 'btn-primary' => $by === $grouping, 'btn-outline-secondary' => $by !== $grouping])>{{ $groupingLabel }}</a>
                    @endforeach
                </div>
            </div>
            <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-arrow-repeat"></i> Show report</button>
        </form>
    </div>

    <div class="row g-3 mb-3">
        @foreach ([
            ['Working time', $duration($total['working']), trans_choice('1 working day|:count working days', $total['days'], ['count' => number_format($total['days'])]).($total['leave_days'] > 0 ? ', '.trans_choice('1 on leave|:count on leave', $total['leave_days'], ['count' => $total['leave_days']]) : ''), 'bi-clock', 'primary', null],
            ['Active time', $duration($total['active']), 'With a part started', 'bi-play-circle', 'success', null],
            ['Idle time', $duration($total['idle']), $total['working'] > 0 ? $rate($total['rate']).' of working time' : 'No working time in these dates', 'bi-hourglass-split', 'danger', $cardBreakdown ? ['How the idle time is worked out', $cardBreakdown('idle')] : null],
            ['Idle with work waiting', $duration($total['idle_waiting']), $total['working'] > 0 ? $rate($total['waiting_rate']).' of working time' : 'No working time in these dates', 'bi-inbox', 'danger', $cardBreakdown ? ['How idle with work waiting is worked out', $cardBreakdown('waiting')] : null],
            ['RFQs waiting while idle', number_format($total['waited_rfqs']), number_format($waitedPending).' still pending', 'bi-list-check', 'danger', null],
            ['Longest idle stretch', $duration($total['longest']), 'Between two parts, in working time', 'bi-pause-circle', 'warning', null],
            ['Parts submitted', number_format($total['submitted']), trans_choice('1 idle alert sent|:count idle alerts sent', $total['alerts'], ['count' => number_format($total['alerts'])]), 'bi-send-check', 'info', null],
        ] as [$figureLabel, $figure, $figureCaption, $figureIcon, $figureTone, $figureBreakdown])
            <div class="col-12 col-sm-6 col-xl">
                <div class="stat-card kpi-card h-100">
                    <div class="kpi-card-head">
                        <span class="stat-label">{{ $figureLabel }}</span>
                        <span class="stat-icon stat-icon-{{ $figureTone }}"><i class="bi {{ $figureIcon }}"></i></span>
                    </div>
                    @if ($figureBreakdown !== null)
                        <div class="stat-value">
                            <button type="button" class="btn btn-link p-0 idle-breakdown-link stat-value-link" title="How it's worked out"
                                    data-idle-breakdown-title="{{ $figureBreakdown[0] }}" data-idle-breakdown="{{ $figureBreakdown[1] }}">{{ $figure }}</button>
                        </div>
                    @else
                        <div class="stat-value">{{ $figure }}</div>
                    @endif
                    <div class="stat-caption">{{ $figureCaption }}</div>
                </div>
            </div>
        @endforeach
    </div>

    <div class="card mb-3">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <span>
                By {{ strtolower(\App\PerformanceReports::IDLE_GROUPINGS[$by]) }},
                {{ $from === $to ? $dayLabel($from) : $dayLabel($from).' – '.$dayLabel($to) }}
            </span>
            @if ($total['unmarked_days'] > 0)
                <span class="badge badge-soft-secondary" title="Leave and half days count once HR Executive approves the attendance sheet.">
                    {{ trans_choice('1 day|:count days', $total['unmarked_days'], ['count' => $total['unmarked_days']]) }} without an approved attendance sheet
                </span>
            @endif
        </div>
        <div class="table-responsive">
            <table class="table table-hover mb-0 report-table">
                <thead>
                    <tr>
                        @if ($manyPeople)
                            <th>Name</th>
                        @endif
                        <th>{{ \App\PerformanceReports::IDLE_GROUPINGS[$by] }}</th>
                        <th class="text-end">Working time</th>
                        <th class="text-end">Active time</th>
                        <th class="text-end">Idle time</th>
                        <th class="text-end">Idle %</th>
                        <th class="text-end">Idle with work waiting</th>
                        <th class="text-end">Longest idle stretch</th>
                        <th class="text-end">Parts submitted</th>
                        <th class="text-end">Idle alerts</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($report['rows'] as $row)
                        <tr>
                            @if ($manyPeople)
                                <td class="fw-semibold">{{ $row['user']->name }}</td>
                            @endif
                            <td class="text-nowrap">
                                @if ($by === 'day')
                                    <a href="{{ request()->fullUrlWithQuery(['from' => $row['from'], 'to' => $row['from']]) }}">{{ $periodLabel($row) }}</a>
                                @else
                                    {{ $periodLabel($row) }}
                                @endif
                                @if ($by === 'day' && $row['leave_days'] > 0)
                                    <span class="badge badge-soft-secondary">On leave</span>
                                @elseif ($by !== 'day' && $row['leave_days'] > 0)
                                    <div class="text-muted-soft small">{{ trans_choice('1 day on leave|:count days on leave', $row['leave_days'], ['count' => $row['leave_days']]) }}</div>
                                @endif
                            </td>
                            <td class="text-end">{{ $duration($row['working']) }}</td>
                            <td class="text-end">{{ $duration($row['active']) }}</td>
                            <td class="text-end fw-semibold">
                                <button type="button" class="btn btn-link p-0 idle-breakdown-link fw-semibold" title="How it's worked out" data-idle-breakdown-title="How the idle time is worked out"
                                        data-idle-breakdown="{{ route('admin.reports.gm-operations-idle.breakdown', ['user' => $row['user']->id, 'from' => $row['from'], 'to' => $row['to']]) }}">{{ $duration($row['idle']) }}</button>
                            </td>
                            <td class="text-end">{{ $rate($row['rate']) }}</td>
                            <td class="text-end fw-semibold">
                                <button type="button" class="btn btn-link p-0 idle-breakdown-link fw-semibold" title="How it's worked out" data-idle-breakdown-title="How idle with work waiting is worked out"
                                        data-idle-breakdown="{{ route('admin.reports.gm-operations-idle.breakdown', ['user' => $row['user']->id, 'from' => $row['from'], 'to' => $row['to'], 'show' => 'waiting']) }}">{{ $duration($row['idle_waiting']) }}</button>
                            </td>
                            <td class="text-end">{{ $row['longest'] > 0 ? $duration($row['longest']) : '—' }}</td>
                            <td class="text-end">{{ number_format($row['submitted']) }}</td>
                            <td class="text-end">{{ number_format($row['alerts']) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $manyPeople ? 10 : 9 }}" class="text-center text-muted-soft py-4">No working time in these dates.</td>
                        </tr>
                    @endforelse
                </tbody>
                @if ($report['rows']->count() > 1)
                    <tfoot>
                        @if ($manyPeople)
                            @foreach ($report['people'] as $person)
                                <tr class="fw-semibold">
                                    <td colspan="2">{{ $person['user']->name }}</td>
                                    <td class="text-end">{{ $duration($person['working']) }}</td>
                                    <td class="text-end">{{ $duration($person['active']) }}</td>
                                    <td class="text-end">{{ $duration($person['idle']) }}</td>
                                    <td class="text-end">{{ $rate($person['rate']) }}</td>
                                    <td class="text-end">{{ $duration($person['idle_waiting']) }}</td>
                                    <td class="text-end">{{ $person['longest'] > 0 ? $duration($person['longest']) : '—' }}</td>
                                    <td class="text-end">{{ number_format($person['submitted']) }}</td>
                                    <td class="text-end">{{ number_format($person['alerts']) }}</td>
                                </tr>
                            @endforeach
                        @endif
                        <tr class="fw-bold">
                            <td @if ($manyPeople) colspan="2" @endif>Total</td>
                            <td class="text-end">{{ $duration($total['working']) }}</td>
                            <td class="text-end">{{ $duration($total['active']) }}</td>
                            <td class="text-end">{{ $duration($total['idle']) }}</td>
                            <td class="text-end">{{ $rate($total['rate']) }}</td>
                            <td class="text-end">{{ $duration($total['idle_waiting']) }}</td>
                            <td class="text-end">{{ $total['longest'] > 0 ? $duration($total['longest']) : '—' }}</td>
                            <td class="text-end">{{ number_format($total['submitted']) }}</td>
                            <td class="text-end">{{ number_format($total['alerts']) }}</td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
    </div>

    {{-- The RFQs that waited at the step while they were idle. --}}
    <div class="card mb-3">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <span>RFQs waiting while idle</span>
            <span class="text-muted-soft small">
                {{ trans_choice('1 RFQ|:count RFQs', $total['waited_rfqs'], ['count' => number_format($total['waited_rfqs'])]) }},
                {{ number_format($waitedPending) }} still pending
            </span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover mb-0 report-table">
                <thead>
                    <tr>
                        @if ($manyPeople)
                            <th>Name</th>
                        @endif
                        <th>RFQ</th>
                        <th>Reached {{ $operationsName }}</th>
                        <th>Waited until</th>
                        <th class="text-end">Idle while it waited</th>
                        <th>Status now</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($report['waited'] as $waited)
                        <tr>
                            @if ($manyPeople)
                                <td class="fw-semibold">{{ $waited['user']->name }}</td>
                            @endif
                            <td>{!! $rfqLink($waited['rfq'], $waited['part'], $waited['label']) !!}</td>
                            <td class="text-nowrap">{{ $waited['reached']->format('M d, Y g:i A') }}</td>
                            <td class="text-nowrap">
                                @if ($waited['left'] !== null)
                                    {{ $waited['left']->format('M d, Y g:i A') }}
                                @else
                                    <span class="badge badge-soft-danger">Still waiting</span>
                                @endif
                            </td>
                            <td class="text-end">
                                <button type="button" class="btn btn-link p-0 idle-breakdown-link" title="How it's worked out" data-idle-breakdown-title="How idle while it waited is worked out"
                                        data-idle-breakdown="{{ route('admin.reports.gm-operations-idle.breakdown', ['user' => $waited['user']->id, 'from' => $from, 'to' => $to, 'show' => 'rfq', 'rfq' => $waited['rfq_id'], 'part' => $waited['part']]) }}">{{ $duration($waited['seconds']) }}</button>
                            </td>
                            <td>
                                @if ($waited['rfq'] !== null)
                                    <span class="badge {{ $waited['rfq']->statusBadgeClass() }}">{{ $waited['rfq']->statusLabel() }}</span>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $manyPeople ? 6 : 5 }}" class="text-center text-muted-soft py-4">No RFQs waited while they were idle in these dates.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- A single day: what filled it, in order. --}}
    @foreach ($report['timelines'] as $timeline)
        <div class="card mb-3">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span>{{ $timeline['user']->name }}'s day, {{ \Carbon\CarbonImmutable::parse($timeline['date'])->format('D, M d, Y') }}</span>
                @if ($timeline['time_off'] !== null)
                    <span class="badge badge-soft-secondary">Half day · {{ $timeline['time_off'] }}</span>
                @endif
            </div>
            <div class="table-responsive">
                <table class="table mb-0 report-table">
                    <thead>
                        <tr>
                            <th>From</th>
                            <th>To</th>
                            <th>What</th>
                            <th class="text-end">Working time</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($timeline['entries'] as $entry)
                            <tr>
                                <td class="text-nowrap">{{ $entry['from']->format('g:i A') }}</td>
                                <td class="text-nowrap">{{ $entry['to']->format('g:i A') }}</td>
                                <td>
                                    @if ($entry['kind'] === 'idle')
                                        <span class="badge badge-soft-danger">Idle</span>
                                        @if ($entry['waiting'] > 0)
                                            <span class="text-muted-soft small">· {{ $entry['waiting'] === $entry['seconds'] ? 'work waiting throughout' : 'work waiting for '.$duration($entry['waiting']) }}</span>
                                        @endif
                                        @if ($entry['parts']->isNotEmpty())
                                            <div class="small">
                                                <span class="text-muted-soft">Waiting:</span>
                                                @foreach ($entry['parts'] as $waitingPart)
                                                    {!! $rfqLink($waitingPart['rfq'], $waitingPart['part'], $waitingPart['label']) !!}@if (! $loop->last), @endif
                                                @endforeach
                                            </div>
                                        @endif
                                    @else
                                        <span class="badge badge-soft-success">Working</span>
                                        @if ($entry['rfq'] !== null)
                                            @can('rfqs.view')
                                                <a href="{{ $entry['rfq']->detailsUrl($entry['part']) }}" class="fw-semibold">{{ $entry['label'] }}</a>
                                            @else
                                                <span class="fw-semibold">{{ $entry['label'] }}</span>
                                            @endcan
                                        @else
                                            <span class="text-muted-soft">{{ $entry['label'] }}</span>
                                        @endif
                                        @if ($entry['submitted'])
                                            <span class="text-muted-soft small">· submitted</span>
                                        @endif
                                    @endif
                                </td>
                                <td class="text-end">{!! $entry['seconds'] > 0 ? e($duration($entry['seconds'])) : '<span class="text-muted-soft small">Outside working hours</span>' !!}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="text-center text-muted-soft py-4">{{ $timeline['leave_days'] > 0 ? 'On leave.' : 'Nothing started this day.' }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endforeach

    @include('admin.reports.performance._how_counted', ['points' => [
        "Working time: each person's own working hours (lunch, days off and company holidays left out), less a day on leave or a half day's time off. Today counts up to now.",
        "Active time: the working time they had a part started at {$operationsName}' step, from Start to Submit, Pause or being sent back.",
        'Idle time: working time less active time. Idle % is idle time ÷ working time × 100.',
        "Idle with work waiting: the idle time when at least one part was waiting at {$operationsName}' step and nobody had started it yet — from when it reached the step (approved by the Head of Business Development, or resumed or returned there) to its first Start. Only a part's latest round is known, so a wait before it was returned isn't counted.",
        "RFQs waiting while idle: each RFQ with a part waiting at {$operationsName}' step, not yet started, during some of their idle working time, and how much. Still pending means the RFQ as a whole isn't finished yet.",
        'Longest idle stretch: the most working time between one part and the next on a single day.',
        "Parts submitted: the parts they submitted to the General Manager.",
        'Idle alerts: the alerts sent to Senior Operations and Admin because parts were waiting and nothing was started.',
        'Leave and half days count once HR Executive approves the attendance sheet.',
        'Pick a day (or click one) to see its stretches, worked and idle, in order.',
        'Click an idle time, an idle with work waiting, or an RFQ\'s idle while it waited, to see how it is worked out: the working hours, each stretch worked, idle or with RFQs waiting, and the RFQs that waited.',
    ]])

    {{-- How an idle time is worked out: filled by public/js/admin.js from gmOperationsIdleBreakdown(). --}}
    <div class="modal fade" id="idleBreakdownModal" tabindex="-1" aria-labelledby="idleBreakdownTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="idleBreakdownTitle"><i class="bi bi-hourglass-split"></i> <span data-idle-breakdown-heading>How the idle time is worked out</span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" data-idle-breakdown-body></div>
            </div>
        </div>
    </div>
@endsection
