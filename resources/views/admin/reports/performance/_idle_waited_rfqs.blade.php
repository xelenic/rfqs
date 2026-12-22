{{--
    The RFQs that waited at GMs Operations' step while the person was idle,
    with how much of their idle time each one waited, in an idle time's
    popup (_idle_breakdown, _idle_waiting_breakdown). Each RFQ counts on its
    own, so when they waited together their times add up to more than idle
    with work waiting, and it says so.

    Each one's figure opens how it's worked out (_idle_rfq_wait).

    Expects: $waited (PerformanceReports::gmOperationsIdleTime()'s waited),
    $idleWaiting (seconds), $from, $to, $exact, $rfqLink, $breakdownUrl,
    $operationsName.
--}}
@if ($waited->isNotEmpty())
    @php
        $waitedSum = (int) $waited->sum('seconds');
    @endphp
    <div class="table-responsive">
        <table class="table table-sm mb-0 report-table idle-breakdown-table">
            <thead>
                <tr>
                    <th>RFQ</th>
                    <th>Reached {{ $operationsName }}</th>
                    <th>Waited until</th>
                    <th class="text-end">Idle while it waited</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($waited as $waitedPart)
                    <tr>
                        <td>{!! $rfqLink($waitedPart['rfq'], $waitedPart['part'], $waitedPart['label']) !!}</td>
                        <td class="text-nowrap">{{ $waitedPart['reached']->format('M d, Y g:i A') }}</td>
                        <td class="text-nowrap">
                            @if ($waitedPart['left'] !== null)
                                {{ $waitedPart['left']->format('M d, Y g:i A') }}
                            @else
                                <span class="badge badge-soft-danger">Still waiting</span>
                            @endif
                        </td>
                        <td class="text-end text-nowrap">
                            <button type="button" class="btn btn-link p-0 idle-breakdown-link" title="How it's worked out"
                                    data-idle-breakdown="{{ $breakdownUrl(['from' => $from, 'to' => $to, 'show' => 'rfq', 'rfq' => $waitedPart['rfq_id'], 'part' => $waitedPart['part']], 'rfq') }}">{{ $exact($waitedPart['seconds']) }}</button>
                        </td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr class="fw-bold">
                    <td colspan="3">Added up</td>
                    <td class="text-end text-nowrap">{{ $exact($waitedSum) }}</td>
                </tr>
            </tfoot>
        </table>
    </div>
    <p class="small text-muted-soft mt-2 mb-0">
        <i class="bi bi-info-circle"></i>
        Each RFQ's "Idle while it waited" is the part of their idle time while that RFQ waited: only working hours, and not while they had another part started.
        @if ($waitedSum > $idleWaiting)
            These add up to {{ $exact($waitedSum) }}, more than the {{ $exact($idleWaiting) }} idle with work waiting, because two or more RFQs often waited at the same time:
            those minutes count once in idle with work waiting, but once for each RFQ here.
        @endif
    </p>
@endif
