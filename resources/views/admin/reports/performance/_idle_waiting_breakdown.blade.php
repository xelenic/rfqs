{{--
    How idle with work waiting is worked out, in an idle time's popup
    (_idle_breakdown with $show 'waiting'): the working time parts waited at
    GMs Operations' step, unstarted by anyone, less the time the person had
    a part started. One day: each stretch when something waited (joined),
    and the RFQs that waited. A week or a month: each day's figures, a day
    opening its own.

    Expects what _idle_breakdown has, with its helpers ($exact, $rate, $time,
    $breakdownUrl, $rfqLink, $singleDay, $day).
--}}
{{-- The sum. --}}
<div class="idle-sum mb-3" data-idle-sum>
    <div class="idle-sum-row"><span>RFQs waiting, in working hours</span><span>{{ $exact($total['waiting_working']) }}</span></div>
    <div class="idle-sum-row"><span><span class="idle-sum-sign">−</span> While they had a part started</span><span>{{ $exact($total['waiting_working'] - $total['idle_waiting']) }}</span></div>
    <div class="idle-sum-row is-result"><span><span class="idle-sum-sign">=</span> Idle with work waiting</span><span>{{ $exact($total['idle_waiting']) }}</span></div>
    @if ($total['working'] > 0)
        <div class="idle-sum-rate">
            {{ $exact($total['idle_waiting']) }} ÷ {{ $exact($total['working']) }} working time × 100 = <strong>{{ $rate($total['waiting_rate']) }}</strong>
        </div>
        <div class="idle-sum-rate">
            It's part of the
            <button type="button" class="btn btn-link p-0 idle-breakdown-link" data-idle-breakdown="{{ $breakdownUrl(['from' => $from, 'to' => $to], 'idle') }}">{{ $exact($total['idle']) }} idle time</button>{{ $total['idle'] > $total['idle_waiting'] ? '; for the other '.$exact($total['idle'] - $total['idle_waiting']).', nothing was waiting.' : '.' }}
        </div>
    @endif
</div>

@if ($singleDay)
    @if ($day === null)
        <p class="text-muted-soft mb-0">No working time this day: a day off, a company holiday, or not one of their working days.</p>
    @elseif ($day['leave_days'] > 0)
        <p class="small mb-0">The approved attendance sheet has them on leave this day, so none of it counts as working time, and nothing is idle.</p>
    @else
        {{-- 1. When RFQs were waiting. --}}
        <h6 class="idle-breakdown-heading"><span class="idle-step">1</span> When RFQs were waiting · {{ $exact($day['waiting_working']) }}</h6>
        <p class="small mb-2">
            An RFQ waits at {{ $operationsName }}' step from when it reaches it (approved by the Head of Business Development, or resumed or returned there) until someone first starts it.
            RFQs waiting at the same time are joined into one stretch, and only working hours count.
        </p>
        @if ($day['waiting_windows']->isEmpty())
            <p class="small text-muted-soft mb-0">Nothing was waiting at {{ $operationsName }}' step during their working hours this day.</p>
        @else
            <div class="table-responsive">
                <table class="table table-sm mb-0 report-table idle-breakdown-table">
                    <thead>
                        <tr>
                            <th>From</th>
                            <th>To</th>
                            <th>RFQs waiting</th>
                            <th class="text-end">Waiting</th>
                            <th class="text-end">Part started</th>
                            <th class="text-end">Idle, work waiting</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($day['waiting_windows'] as $window)
                            @php
                                $clock = $window['to']->getTimestamp() - $window['from']->getTimestamp();
                            @endphp
                            <tr @class(['is-idle' => $window['idle'] > 0])>
                                <td class="text-nowrap">{{ $time($window['from']) }}</td>
                                <td class="text-nowrap">{{ $time($window['to']) }}</td>
                                <td>
                                    @foreach ($window['parts'] as $waitingPart)
                                        {!! $rfqLink($waitingPart['rfq'], $waitingPart['part'], $waitingPart['label']) !!}@if (! $loop->last), @endif
                                    @endforeach
                                    @if ($clock > $window['working'])
                                        <div class="text-muted-soft small">{{ $exact($clock) }} by the clock; lunch isn't counted.</div>
                                    @endif
                                </td>
                                <td class="text-end text-nowrap">{{ $exact($window['working']) }}</td>
                                <td class="text-end text-nowrap">
                                    @if ($window['busy'] > 0)
                                        {{ $exact($window['busy']) }}
                                        <div class="text-muted-soft small">
                                            on
                                            @foreach ($window['worked_on'] as $workedOn)
                                                {!! $rfqLink($workedOn['rfq'], $workedOn['part'], $workedOn['label']) !!}@if (! $loop->last), @endif
                                            @endforeach
                                        </div>
                                    @else
                                        <span class="text-muted-soft">—</span>
                                    @endif
                                </td>
                                <td class="text-end text-nowrap fw-semibold">{{ $exact($window['idle']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="fw-bold">
                            <td colspan="3">Total</td>
                            <td class="text-end text-nowrap">{{ $exact($day['waiting_working']) }}</td>
                            <td class="text-end text-nowrap">{{ $exact($day['waiting_working'] - $day['idle_waiting']) }}</td>
                            <td class="text-end text-nowrap">{{ $exact($day['idle_waiting']) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <p class="small text-muted-soft mt-2 mb-0">
                <i class="bi bi-info-circle"></i> Time an RFQ waited while they had another part started isn't idle: they were working. Only the rest counts.
            </p>
        @endif
        @if ($day['counted_until'] !== null)
            <p class="small text-muted-soft mt-2 mb-0"><i class="bi bi-clock"></i> Today counts up to {{ $time($day['counted_until']) }}; the rest of the day isn't in yet.</p>
        @endif

        {{-- 2. The RFQs that waited. --}}
        <h6 class="idle-breakdown-heading mt-3"><span class="idle-step">2</span> The RFQs that waited while they were idle</h6>
        @if ($waited->isEmpty())
            <p class="small text-muted-soft mb-0">No RFQ waited while they were idle this day.</p>
        @endif
        @include('admin.reports.performance._idle_waited_rfqs', ['idleWaiting' => $day['idle_waiting']])
    @endif
@else
    {{-- A week or a month: day by day. --}}
    <h6 class="idle-breakdown-heading"><span class="idle-step"><i class="bi bi-calendar3"></i></span> Day by day</h6>
    <p class="small mb-2">Each day's idle with work waiting is its waiting time less the time they had a part started, and they're added up. Click a day to see when RFQs waited.</p>
    <div class="table-responsive">
        <table class="table table-sm table-hover mb-0 report-table idle-breakdown-table">
            <thead>
                <tr>
                    <th>Day</th>
                    <th class="text-end">Idle</th>
                    <th class="text-end">RFQs waiting</th>
                    <th class="text-end">Part started</th>
                    <th class="text-end">Idle, work waiting</th>
                    <th class="text-end">Of working time</th>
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
                        <td class="text-end text-nowrap">{{ $exact($theDay['idle']) }}</td>
                        <td class="text-end text-nowrap">{{ $exact($theDay['waiting_working']) }}</td>
                        <td class="text-end text-nowrap">{{ $exact($theDay['waiting_working'] - $theDay['idle_waiting']) }}</td>
                        <td class="text-end text-nowrap fw-semibold">{{ $exact($theDay['idle_waiting']) }}</td>
                        <td class="text-end text-nowrap">{{ $theDay['working'] > 0 ? $rate(round($theDay['idle_waiting'] / $theDay['working'] * 100, 2)) : '—' }}</td>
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
                        <td class="text-end text-nowrap">{{ $exact($total['idle']) }}</td>
                        <td class="text-end text-nowrap">{{ $exact($total['waiting_working']) }}</td>
                        <td class="text-end text-nowrap">{{ $exact($total['waiting_working'] - $total['idle_waiting']) }}</td>
                        <td class="text-end text-nowrap">{{ $exact($total['idle_waiting']) }}</td>
                        <td class="text-end text-nowrap">{{ $rate($total['waiting_rate']) }}</td>
                    </tr>
                </tfoot>
            @endif
        </table>
    </div>
@endif
