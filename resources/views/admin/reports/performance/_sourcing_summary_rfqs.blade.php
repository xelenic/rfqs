{{--
    The RFQs behind one of the Sourcing Summary's figures — the popup opened
    by clicking it (#summaryRfqsModal on sourcing_summary, filled by
    public/js/admin.js from Admin\PerformanceReportController::
    sourcingSummaryRfqs()). One line an RFQ, as it's counted
    (PerformanceReports::sourcingSummaryRfqs()), with each of its parts in
    the figure: whose, when they finalized or received it, and where it is
    now. The RFQs and their items add up to the figure clicked.

    Expects: $rfqs (rows, rfqs, items, asOf), $list ('finalized', 'pending'
    or 'customer'), $figure ('rfqs' or 'items'), $person (null for the
    Total: everyone picked), $from, $to.
--}}
@php
    $dayLabel = fn (string $day) => \Carbon\CarbonImmutable::parse($day)->format('d-m-Y');
    $period = $from === $to ? $dayLabel($from) : $dayLabel($from).' to '.$dayLabel($to);
    $isItems = $figure === 'items';
    $isFinalized = $list === 'finalized';
    $isToday = $rfqs['asOf'] === \App\Models\Setting::today();
    $rows = $rfqs['rows'];
    $anySplit = $rows->contains(fn (array $row) => $row['rfq']->isSplit());
    $columns = 6 + ($person === null ? 1 : 0) + ($anySplit ? 1 : 0);

    $title = match (true) {
        $isFinalized && $isItems => 'Total items in Finalized RFQ',
        $isFinalized => 'RFQ Finalized Successfully',
        $list === 'pending' && $isItems => 'Total items in Pending RFQ',
        $list === 'pending' => 'No of Pending RFQ',
        default => 'RFQ pending for Customer Clarifications',
    };
    $when = match (true) {
        $isFinalized => $from === $to ? 'Finalized on '.$dayLabel($from) : 'Finalized from '.$period,
        $isToday => 'Still with '.($person === null ? 'them' : $person->name).' now',
        default => 'At the end of '.$dayLabel($rfqs['asOf']),
    };

    // Where a part is now: [label, tone] — the RFQ's own status once it's
    // closed or stopped as a whole, else the part's.
    $statusNow = function (\App\Models\Rfq $rfq, array $part): array {
        $pivot = $rfq->assigneeForPart($part['part'])?->pivot;
        $stopped = fn (string $status) => $part['customerNow'] ? [$status.' · waiting for customer', 'orange'] : [$status, 'secondary'];

        return match (true) {
            $rfq->isClosed() => ['Closed', 'success'],
            $rfq->status !== 'Pending' => $stopped($rfq->status),
            $pivot === null => ['No longer assigned', 'secondary'],
            $pivot->isStopped() => $stopped($pivot->status),
            $pivot->finalized_at !== null => $pivot->stageAfterFinalize(),
            $pivot->isRejectedBySourcing() => ['Rejected to Data Entry', 'danger'],
            $pivot->isAwaitingFinalize() => ['Waiting to finalize', 'primary'],
            default => [$pivot->progressLabel(), 'info'],
        };
    };
@endphp

<div class="summary-rfqs" data-breakdown-title="{{ $title }}" data-summary-rfqs-list="{{ $list }}">
    <div class="mb-3">
        <div class="fw-semibold">{{ $person?->name ?? 'Everyone picked' }}</div>
        <div class="text-muted-soft small">{{ $when }}</div>
    </div>

    {{-- What the figure is: the RFQs, or their items added up. --}}
    <div class="summary-rfqs-sum mb-3" data-summary-rfqs-sum>
        <div class="summary-rfqs-figure {{ $isItems ? '' : 'is-clicked' }}">
            <span class="summary-rfqs-value">{{ number_format($rfqs['rfqs']) }}</span>
            <span class="summary-rfqs-label">{{ trans_choice('RFQ|RFQs', $rfqs['rfqs']) }}</span>
        </div>
        <div class="summary-rfqs-figure {{ $isItems ? 'is-clicked' : '' }}">
            <span class="summary-rfqs-value">{{ number_format($rfqs['items']) }}</span>
            <span class="summary-rfqs-label">{{ trans_choice('item|items', $rfqs['items']) }}</span>
        </div>
        @if ($isItems && $rows->count() > 1 && $rows->count() <= 12)
            <div class="summary-rfqs-sum-line">{{ $rows->map(fn (array $row) => number_format($row['items']))->join(' + ') }} = <strong>{{ number_format($rfqs['items']) }}</strong>, the items of each RFQ below.</div>
        @endif
    </div>

    <div class="table-responsive">
        <table class="table table-sm mb-0 report-table summary-rfqs-table" data-summary-rfqs-table>
            <thead>
                <tr>
                    <th>RFQ number</th>
                    <th>Customer code</th>
                    <th>Priority</th>
                    <th class="text-end {{ $isItems ? 'summary-rfqs-focus' : '' }}">Items</th>
                    @if ($person === null)
                        <th>Sourcing</th>
                    @endif
                    @if ($anySplit)
                        <th>Part</th>
                    @endif
                    <th>{{ $isFinalized ? 'Finalized' : 'Received' }}</th>
                    <th>Status now</th>
                </tr>
            </thead>
            @forelse ($rows as $row)
                @php
                    $rfq = $row['rfq'];
                    $span = $row['parts']->count();
                @endphp
                {{-- One body an RFQ, a line for each of its parts in the figure. --}}
                <tbody data-summary-rfq="{{ $rfq->rfq_number }}">
                    @foreach ($row['parts'] as $part)
                        @php [$nowLabel, $nowTone] = $statusNow($rfq, $part); @endphp
                        <tr>
                            @if ($loop->first)
                                <td rowspan="{{ $span }}">
                                    @can('rfqs.view')
                                        <a href="{{ $rfq->detailsUrl($span === 1 ? $part['part'] : null) }}" class="fw-semibold text-nowrap">{{ $rfq->rfq_number }}</a>
                                    @else
                                        <span class="fw-semibold text-nowrap">{{ $rfq->rfq_number }}</span>
                                    @endcan
                                    @if ($rfq->subject)
                                        <div class="text-muted-soft small summary-rfqs-subject">{{ $rfq->subject }}</div>
                                    @endif
                                </td>
                                <td rowspan="{{ $span }}" class="text-nowrap">{{ $rfq->wc_number ?: '—' }}</td>
                                <td rowspan="{{ $span }}"><span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span></td>
                                <td rowspan="{{ $span }}" class="text-end {{ $isItems ? 'summary-rfqs-focus fw-semibold' : '' }}">{{ number_format($row['items']) }}</td>
                            @endif
                            @if ($person === null)
                                <td class="text-nowrap">
                                    @if ($part['person'])
                                        <span class="d-inline-flex align-items-center gap-2">
                                            <x-avatar :user="$part['person']" class="assignee-avatar" />
                                            <span>{{ $part['person']->name }}</span>
                                        </span>
                                    @else
                                        —
                                    @endif
                                </td>
                            @endif
                            @if ($anySplit)
                                <td class="text-nowrap">{{ $rfq->isSplit() ? 'P'.$part['part'].' of P'.$rfq->splitTotal() : '—' }}</td>
                            @endif
                            <td class="text-nowrap">{{ $part['at']->toBusinessTimezone()->format('M d, Y g:i A') }}</td>
                            <td><span class="badge badge-soft-{{ $nowTone }}">{{ $nowLabel }}</span></td>
                        </tr>
                    @endforeach
                </tbody>
            @empty
                <tbody>
                    <tr>
                        <td colspan="{{ $columns }}" class="text-center text-muted-soft py-4">No RFQs.</td>
                    </tr>
                </tbody>
            @endforelse
            @if ($rows->isNotEmpty())
                <tfoot>
                    <tr class="report-total">
                        <th colspan="3">{{ trans_choice('1 RFQ|:count RFQs', $rfqs['rfqs'], ['count' => number_format($rfqs['rfqs'])]) }}</th>
                        <th class="text-end {{ $isItems ? 'summary-rfqs-focus' : '' }}">{{ number_format($rfqs['items']) }}</th>
                        <th colspan="{{ $columns - 4 }}"></th>
                    </tr>
                </tfoot>
            @endif
        </table>
    </div>

    <ul class="small text-muted-soft mt-3 mb-0 ps-3">
        @if ($isFinalized)
            <li>The RFQs {{ $person === null ? 'Sourcing' : 'they' }} finalized (Sourcing's Finalize) in these dates, with when.</li>
        @elseif ($list === 'pending')
            <li>The RFQs {{ $person === null ? 'Sourcing' : 'they' }} had been given and hadn't finalized{{ $isToday ? '' : ' by the end of that day' }}. Those waiting for the customer's clarification are counted on their own, and cancelled ones aren't counted.</li>
            <li>Received: when they first started on it, else when it was given to them.</li>
        @else
            <li>The RFQs {{ $person === null ? 'Sourcing' : 'they' }} had been given, put on hold to wait for the customer's clarification{{ $isToday ? '' : ' at the end of that day' }}.</li>
            <li>Received: when they first started on it, else when it was given to them.</li>
        @endif
        <li>An RFQ counts once, with all its items, however many of its parts are here{{ $person === null ? ' and whoever had them' : '' }}.</li>
        <li>Status now: where the RFQ is today{{ $isToday && ! $isFinalized ? '' : ', so it may have moved on since' }}.</li>
    </ul>
</div>
