{{--
    Where one part of an RFQ is now, as a badge — the RFQ's own status once
    it's closed or stopped as a whole, else the part's. For the report
    popups that list RFQs: the Sourcing Summary's (_sourcing_summary_rfqs)
    and the Procurement Evaluation's (_evaluation_details).

    Expects: $rfq (with its assignees), $part (its number), $customerNow
    (whether it's waiting for the customer's clarification now).
--}}
@php
    $pivot = $rfq->assigneeForPart($part)?->pivot;
    $stopped = fn (string $status) => $customerNow ? [$status.' · waiting for customer', 'orange'] : [$status, 'secondary'];

    [$nowLabel, $nowTone] = match (true) {
        $rfq->isClosed() => ['Closed', 'success'],
        $rfq->status !== 'Pending' => $stopped($rfq->status),
        $pivot === null => ['No longer assigned', 'secondary'],
        $pivot->isStopped() => $stopped($pivot->status),
        $pivot->finalized_at !== null => $pivot->stageAfterFinalize(),
        $pivot->isRejectedBySourcing() => ['Rejected to Data Entry', 'danger'],
        $pivot->isAwaitingFinalize() => ['Waiting to finalize', 'primary'],
        default => [$pivot->progressLabel(), 'info'],
    };
@endphp
<span class="badge badge-soft-{{ $nowTone }}">{{ $nowLabel }}</span>
