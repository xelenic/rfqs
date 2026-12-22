{{--
    How an idle time on the idle time report is worked out: the popup's
    content (Admin\PerformanceReportController::gmOperationsIdleBreakdown(),
    loaded by public/js/admin.js into gm_operations_idle's #idleBreakdownModal).
    One day: the sum, their working hours, the day in order (each stretch,
    worked or idle), and idle with work waiting with the RFQs that waited. A
    week or a month: the sum and each day's figures, a day opening its own.
    With $show 'waiting' it's idle with work waiting instead
    (_idle_waiting_breakdown), and with 'rfq' one RFQ's "Idle while it
    waited" ($wait, _idle_rfq_wait). Times are to the second here, so the
    sums add up exactly; the report itself shows whole minutes.

    Expects: $person, $from, $to, $days (PerformanceReports::gmOperationsIdleTime()'s
    days for $person), $total, $waited, $back (null, or the week or month a day
    was opened from: from, to), $backPeople (null, or the people of the summary
    card it was opened from), $show ('idle', 'waiting' or 'rfq'), $wait
    (with 'rfq': PerformanceReports::gmOperationsWaitedPart()), $operationsName.
--}}
@php
    $exact = fn (int $seconds) => \App\Models\Setting::exactDurationLabel($seconds);
    $rate = fn (?float $rate) => $rate === null ? '—' : number_format($rate, 2).'%';
    $time = fn (\Carbon\CarbonInterface $at) => $at->format('g:i A');
    $rangeLabel = fn (string $rangeFrom, string $rangeTo) => $rangeFrom === $rangeTo
        ? \Carbon\CarbonImmutable::parse($rangeFrom)->format('D, M d, Y')
        : \Carbon\CarbonImmutable::parse($rangeFrom)->format('M d').' – '.\Carbon\CarbonImmutable::parse($rangeTo)->format('M d, Y');
    $breakdownUrl = fn (array $query, ?string $kind = null) => route('admin.reports.gm-operations-idle.breakdown', ['user' => $person->id] + $query + (($kind ?? $show) === 'idle' ? [] : ['show' => $kind ?? $show]));
    $rfqLink = function (?\App\Models\Rfq $rfq, int $part, string $label): string {
        if ($rfq === null) {
            return '<span class="text-muted-soft">'.e($label).'</span>';
        }

        return auth()->user()->can('rfqs.view')
            ? '<a href="'.e($rfq->detailsUrl($part)).'" class="fw-semibold">'.e($label).'</a>'
            : '<span class="fw-semibold">'.e($label).'</span>';
    };
    $singleDay = $from === $to;
    $day = $singleDay ? $days->first() : null;
@endphp

<div class="idle-breakdown" data-breakdown-title="{{ match ($show) { 'waiting' => 'How idle with work waiting is worked out', 'rfq' => 'How idle while it waited is worked out', default => 'How the idle time is worked out' } }}">
    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
        <div>
            <div class="fw-semibold">{{ $person->name }}@if ($show === 'rfq') · {!! $rfqLink($wait['rfq'], $wait['part'], $wait['label']) !!}@endif</div>
            <div class="text-muted-soft small">{{ $show === 'rfq' ? 'The report\'s dates: '.$rangeLabel($from, $to) : $rangeLabel($from, $to) }}</div>
        </div>
        @if ($back !== null)
            <button type="button" class="btn btn-sm btn-outline-secondary" data-idle-breakdown="{{ $breakdownUrl($back) }}">
                <i class="bi bi-arrow-left"></i> Back to {{ $rangeLabel($back['from'], $back['to']) }}
            </button>
        @elseif ($backPeople !== null)
            <button type="button" class="btn btn-sm btn-outline-secondary" data-idle-breakdown="{{ route('admin.reports.gm-operations-idle.breakdown', ['people' => $backPeople, 'from' => $from, 'to' => $to] + ($show === 'waiting' ? ['show' => 'waiting'] : [])) }}">
                <i class="bi bi-arrow-left"></i> Back to everyone
            </button>
        @endif
    </div>

    @if ($show === 'waiting')
        @include('admin.reports.performance._idle_waiting_breakdown')
    @elseif ($show === 'rfq')
        @include('admin.reports.performance._idle_rfq_wait')
    @else
    {{-- The sum. --}}
    <div class="idle-sum mb-3" data-idle-sum>
        <div class="idle-sum-row"><span>Working time</span><span>{{ $exact($total['working']) }}</span></div>
        <div class="idle-sum-row"><span><span class="idle-sum-sign">−</span> Active time</span><span>{{ $exact($total['active']) }}</span></div>
        <div class="idle-sum-row is-result"><span><span class="idle-sum-sign">=</span> Idle time</span><span>{{ $exact($total['idle']) }}</span></div>
        @if ($total['working'] > 0)
            <div class="idle-sum-rate">
                Idle % = {{ $exact($total['idle']) }} ÷ {{ $exact($total['working']) }} × 100 = <strong>{{ $rate($total['rate']) }}</strong>
            </div>
        @endif
    </div>

    @if ($singleDay)
        @if ($day === null)
            <p class="text-muted-soft mb-0">No working time this day: a day off, a company holiday, or not one of their working days.</p>
        @else
            {{-- 1. Working time. --}}
            <h6 class="idle-breakdown-heading"><span class="idle-step">1</span> Working time · {{ $exact($day['working']) }}</h6>
            @if ($day['leave_days'] > 0)
                <p class="small mb-3">The approved attendance sheet has them on leave this day, so none of it counts as working time, and none of it is idle.</p>
            @else
                <p class="small mb-1">Their working hours this day. Lunch, and anything outside these hours, isn't counted:</p>
                <ul class="idle-periods">
                    @foreach ($day['periods'] as $period)
                        <li>{{ $time($period['from']) }} – {{ $time($period['to']) }} <span class="text-muted-soft">· {{ $exact($period['seconds']) }}</span></li>
                    @endforeach
                </ul>
                @if ($day['time_off'] !== null)
                    <p class="small text-muted-soft mb-1"><i class="bi bi-calendar2-minus"></i> Half day · {{ $day['time_off'] }}: that time is taken out.</p>
                @endif
                @if ($day['counted_until'] !== null)
                    <p class="small text-muted-soft mb-1"><i class="bi bi-clock"></i> Today counts up to {{ $time($day['counted_until']) }}; the rest of the day isn't in yet.</p>
                @endif
                @if ($day['unmarked_days'] > 0)
                    <p class="small text-muted-soft mb-1"><i class="bi bi-info-circle"></i> This day's attendance sheet isn't approved yet, so leave or a half day isn't taken out.</p>
                @endif
            @endif

            @if ($day['entries']->isNotEmpty())
                {{-- 2. The day in order: active and idle. --}}
                @php
                    $listedActive = (int) $day['entries']->where('kind', 'active')->sum('seconds');
                @endphp
                <h6 class="idle-breakdown-heading mt-3"><span class="idle-step">2</span> Active time · {{ $exact($day['active']) }}, idle time · {{ $exact($day['idle']) }}</h6>
                <p class="small mb-2">
                    The day in order. Active is the time they had a part started at {{ $operationsName }}' step, from Start to Submit, Pause or being sent back.
                    Idle is the working time in between, with nothing started.
                </p>
                <div class="table-responsive">
                    <table class="table table-sm mb-0 report-table idle-breakdown-table">
                        <thead>
                            <tr>
                                <th>From</th>
                                <th>To</th>
                                <th>What</th>
                                <th class="text-end">Active</th>
                                <th class="text-end">Idle</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($day['entries'] as $entry)
                                @php
                                    $clock = $entry['to']->getTimestamp() - $entry['from']->getTimestamp();
                                @endphp
                                <tr @class(['is-idle' => $entry['kind'] === 'idle'])>
                                    <td class="text-nowrap">{{ $time($entry['from']) }}</td>
                                    <td class="text-nowrap">{{ $time($entry['to']) }}</td>
                                    <td>
                                        @if ($entry['kind'] === 'idle')
                                            <span class="badge badge-soft-danger">Idle</span>
                                            @if ($entry['waiting'] > 0)
                                                <span class="text-muted-soft small">· {{ $entry['waiting'] === $entry['seconds'] ? 'work waiting throughout' : 'work waiting for '.$exact($entry['waiting']) }}</span>
                                            @else
                                                <span class="text-muted-soft small">· nothing waiting</span>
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
                                            {!! $rfqLink($entry['rfq'], $entry['part'], $entry['label']) !!}
                                            @if ($entry['submitted'])
                                                <span class="text-muted-soft small">· submitted</span>
                                            @endif
                                        @endif
                                        @if ($entry['seconds'] > 0 && $clock > $entry['seconds'])
                                            <div class="text-muted-soft small">{{ $exact($clock) }} by the clock; lunch, or time outside working hours, isn't counted.</div>
                                        @endif
                                    </td>
                                    <td class="text-end text-nowrap">
                                        @if ($entry['kind'] === 'active')
                                            {!! $entry['seconds'] > 0 ? e($exact($entry['seconds'])) : '<span class="text-muted-soft small">Outside working hours</span>' !!}
                                        @endif
                                    </td>
                                    <td class="text-end text-nowrap fw-semibold">
                                        @if ($entry['kind'] === 'idle')
                                            {{ $exact($entry['seconds']) }}
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="fw-bold">
                                <td colspan="3">Total</td>
                                <td class="text-end text-nowrap">{{ $exact($day['active']) }}</td>
                                <td class="text-end text-nowrap">{{ $exact($day['idle']) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                @if ($listedActive > $day['active'])
                    <p class="small text-muted-soft mt-2 mb-0">
                        <i class="bi bi-info-circle"></i> They had two parts started at once for {{ $exact($listedActive - $day['active']) }}; that time counts once, so active time is {{ $exact($day['active']) }}, not {{ $exact($listedActive) }}.
                    </p>
                @endif

                {{-- 3. Idle with work waiting, and the RFQs that waited. --}}
                <h6 class="idle-breakdown-heading mt-3">
                    <span class="idle-step">3</span> Idle with work waiting · {{ $exact($day['idle_waiting']) }}
                    <button type="button" class="btn btn-link btn-sm p-0 ms-auto fw-normal" data-idle-breakdown="{{ $breakdownUrl(['from' => $from, 'to' => $to], 'waiting') }}">How it's worked out <i class="bi bi-arrow-right"></i></button>
                </h6>
                @if ($day['idle_waiting'] > 0)
                    <p class="small mb-2">
                        Of the {{ $exact($day['idle']) }} idle, {{ $exact($day['idle_waiting']) }} had at least one RFQ waiting at {{ $operationsName }}' step that nobody had started.
                        @if ($day['idle'] > $day['idle_waiting'])
                            For the other {{ $exact($day['idle'] - $day['idle_waiting']) }}, nothing was waiting.
                        @endif
                    </p>
                @else
                    <p class="small mb-0">Nothing was waiting at {{ $operationsName }}' step while they were idle this day.</p>
                @endif

                @include('admin.reports.performance._idle_waited_rfqs', ['idleWaiting' => $day['idle_waiting']])
            @endif
        @endif
    @else
        {{-- A week or a month: day by day. --}}
        <h6 class="idle-breakdown-heading"><span class="idle-step"><i class="bi bi-calendar3"></i></span> Day by day</h6>
        <p class="small mb-2">Each day's idle time is its working time less its active time, and they're added up. Click a day to see its hours and stretches.</p>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 report-table idle-breakdown-table">
                <thead>
                    <tr>
                        <th>Day</th>
                        <th class="text-end">Working</th>
                        <th class="text-end">Active</th>
                        <th class="text-end">Idle</th>
                        <th class="text-end">Idle %</th>
                        <th class="text-end">With work waiting</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($days as $theDay)
                        <tr>
                            <td class="text-nowrap">
                                <button type="button" class="btn btn-link p-0 idle-breakdown-link" data-idle-breakdown="{{ $breakdownUrl(['from' => $theDay['date'], 'to' => $theDay['date'], 'back_from' => $from, 'back_to' => $to]) }}">
                                    {{ \Carbon\CarbonImmutable::parse($theDay['date'])->format('D, M d') }}
                                </button>
                                @if ($theDay['leave_days'] > 0)
                                    <span class="badge badge-soft-secondary">On leave</span>
                                @elseif ($theDay['time_off'] !== null)
                                    <span class="badge badge-soft-secondary">Half day</span>
                                @endif
                            </td>
                            <td class="text-end text-nowrap">{{ $exact($theDay['working']) }}</td>
                            <td class="text-end text-nowrap">{{ $exact($theDay['active']) }}</td>
                            <td class="text-end text-nowrap fw-semibold">{{ $exact($theDay['idle']) }}</td>
                            <td class="text-end text-nowrap">{{ $theDay['working'] > 0 ? $rate(round($theDay['idle'] / $theDay['working'] * 100, 2)) : '—' }}</td>
                            <td class="text-end text-nowrap">{{ $exact($theDay['idle_waiting']) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-center text-muted-soft py-3">No working time in these dates.</td>
                        </tr>
                    @endforelse
                </tbody>
                @if ($days->isNotEmpty())
                    <tfoot>
                        <tr class="fw-bold">
                            <td>Total</td>
                            <td class="text-end text-nowrap">{{ $exact($total['working']) }}</td>
                            <td class="text-end text-nowrap">{{ $exact($total['active']) }}</td>
                            <td class="text-end text-nowrap">{{ $exact($total['idle']) }}</td>
                            <td class="text-end text-nowrap">{{ $rate($total['rate']) }}</td>
                            <td class="text-end text-nowrap">{{ $exact($total['idle_waiting']) }}</td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
    @endif
    @endif
</div>
