{{--
    How a summary card's idle time (or, with $show 'waiting', idle with work
    waiting) on the idle time report is worked out when it covers several
    people: the sum, then each person's figures, a name opening their own
    (_idle_breakdown, with back_people for its Back button). The popup's
    content (Admin\PerformanceReportController::gmOperationsIdleBreakdown()).
    Times are to the second, so the sums add up exactly.

    Expects: $from, $to, $rows (PerformanceReports::gmOperationsIdleTime()'s
    people), $total, $show ('idle' or 'waiting'), $operationsName.
--}}
@php
    $exact = fn (int $seconds) => \App\Models\Setting::exactDurationLabel($seconds);
    $rate = fn (?float $rate) => $rate === null ? '—' : number_format($rate, 2).'%';
    $rangeLabel = $from === $to
        ? \Carbon\CarbonImmutable::parse($from)->format('D, M d, Y')
        : \Carbon\CarbonImmutable::parse($from)->format('M d').' – '.\Carbon\CarbonImmutable::parse($to)->format('M d, Y');
    $ids = $rows->map(fn (array $row) => $row['user']->id)->values()->all();
    $personUrl = fn (\App\Models\User $user) => route('admin.reports.gm-operations-idle.breakdown', ['user' => $user->id, 'from' => $from, 'to' => $to] + ($show === 'waiting' ? ['show' => 'waiting'] : []) + ['back_people' => $ids]);
    $waiting = $show === 'waiting';
@endphp

<div class="idle-breakdown" data-breakdown-title="{{ $waiting ? 'How idle with work waiting is worked out' : 'How the idle time is worked out' }}">
    <div class="mb-3">
        <div class="fw-semibold">Everyone picked · {{ trans_choice('1 person|:count people', $rows->count(), ['count' => $rows->count()]) }} in {{ $operationsName }}</div>
        <div class="text-muted-soft small">{{ $rangeLabel }}</div>
    </div>

    {{-- The sum. --}}
    <div class="idle-sum mb-3" data-idle-sum>
        @if ($waiting)
            <div class="idle-sum-row"><span>RFQs waiting, in working hours</span><span>{{ $exact($total['waiting_working']) }}</span></div>
            <div class="idle-sum-row"><span><span class="idle-sum-sign">−</span> While they had a part started</span><span>{{ $exact($total['waiting_working'] - $total['idle_waiting']) }}</span></div>
            <div class="idle-sum-row is-result"><span><span class="idle-sum-sign">=</span> Idle with work waiting</span><span>{{ $exact($total['idle_waiting']) }}</span></div>
            @if ($total['working'] > 0)
                <div class="idle-sum-rate">{{ $exact($total['idle_waiting']) }} ÷ {{ $exact($total['working']) }} working time × 100 = <strong>{{ $rate($total['waiting_rate']) }}</strong></div>
            @endif
        @else
            <div class="idle-sum-row"><span>Working time</span><span>{{ $exact($total['working']) }}</span></div>
            <div class="idle-sum-row"><span><span class="idle-sum-sign">−</span> Active time</span><span>{{ $exact($total['active']) }}</span></div>
            <div class="idle-sum-row is-result"><span><span class="idle-sum-sign">=</span> Idle time</span><span>{{ $exact($total['idle']) }}</span></div>
            @if ($total['working'] > 0)
                <div class="idle-sum-rate">Idle % = {{ $exact($total['idle']) }} ÷ {{ $exact($total['working']) }} × 100 = <strong>{{ $rate($total['rate']) }}</strong></div>
            @endif
        @endif
    </div>

    <h6 class="idle-breakdown-heading"><span class="idle-step"><i class="bi bi-people"></i></span> Person by person</h6>
    <p class="small mb-2">
        @if ($waiting)
            Each person's idle with work waiting is the time RFQs waited in their working hours, less the time they had a part started; everyone's is added up.
        @else
            Each person's idle time is their working time less their active time; everyone's is added up.
        @endif
        The percentage for everyone is the total ÷ everyone's working time, not an average of each person's. Click a name to see theirs.
    </p>
    <div class="table-responsive">
        <table class="table table-sm table-hover mb-0 report-table idle-breakdown-table">
            <thead>
                <tr>
                    <th>Name</th>
                    @if ($waiting)
                        <th class="text-end">Idle</th>
                        <th class="text-end">RFQs waiting</th>
                        <th class="text-end">Part started</th>
                        <th class="text-end">Idle, work waiting</th>
                        <th class="text-end">Of working time</th>
                    @else
                        <th class="text-end">Working</th>
                        <th class="text-end">Active</th>
                        <th class="text-end">Idle</th>
                        <th class="text-end">Idle %</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr>
                        <td class="text-nowrap">
                            <button type="button" class="btn btn-link p-0 idle-breakdown-link" data-idle-breakdown="{{ $personUrl($row['user']) }}">{{ $row['user']->name }}</button>
                        </td>
                        @if ($waiting)
                            <td class="text-end text-nowrap">{{ $exact($row['idle']) }}</td>
                            <td class="text-end text-nowrap">{{ $exact($row['waiting_working']) }}</td>
                            <td class="text-end text-nowrap">{{ $exact($row['waiting_working'] - $row['idle_waiting']) }}</td>
                            <td class="text-end text-nowrap fw-semibold">{{ $exact($row['idle_waiting']) }}</td>
                            <td class="text-end text-nowrap">{{ $rate($row['waiting_rate']) }}</td>
                        @else
                            <td class="text-end text-nowrap">{{ $exact($row['working']) }}</td>
                            <td class="text-end text-nowrap">{{ $exact($row['active']) }}</td>
                            <td class="text-end text-nowrap fw-semibold">{{ $exact($row['idle']) }}</td>
                            <td class="text-end text-nowrap">{{ $rate($row['rate']) }}</td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr class="fw-bold">
                    <td>Everyone</td>
                    @if ($waiting)
                        <td class="text-end text-nowrap">{{ $exact($total['idle']) }}</td>
                        <td class="text-end text-nowrap">{{ $exact($total['waiting_working']) }}</td>
                        <td class="text-end text-nowrap">{{ $exact($total['waiting_working'] - $total['idle_waiting']) }}</td>
                        <td class="text-end text-nowrap">{{ $exact($total['idle_waiting']) }}</td>
                        <td class="text-end text-nowrap">{{ $rate($total['waiting_rate']) }}</td>
                    @else
                        <td class="text-end text-nowrap">{{ $exact($total['working']) }}</td>
                        <td class="text-end text-nowrap">{{ $exact($total['active']) }}</td>
                        <td class="text-end text-nowrap">{{ $exact($total['idle']) }}</td>
                        <td class="text-end text-nowrap">{{ $rate($total['rate']) }}</td>
                    @endif
                </tr>
            </tfoot>
        </table>
    </div>
</div>
