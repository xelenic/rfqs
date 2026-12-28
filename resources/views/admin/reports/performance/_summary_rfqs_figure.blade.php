{{--
    A Sourcing Summary figure that opens the RFQs behind it
    (_sourcing_summary_rfqs) in #summaryRfqsModal. A 0 has none to show, so
    it's just the number.

    Expects: $value, $show (a key of PerformanceReportController::
    SUMMARY_RFQ_FIGURES), $user (null for the Total), $from, $to.
--}}
@if ($value > 0)
    <button type="button" class="btn btn-link p-0 idle-breakdown-link" title="See the RFQs"
            data-summary-rfqs-title="{{ ['finalized' => 'RFQ Finalized Successfully', 'finalized_items' => 'Total items in Finalized RFQ', 'pending' => 'No of Pending RFQ', 'pending_items' => 'Total items in Pending RFQ', 'customer' => 'RFQ pending for Customer Clarifications'][$show] }}"
            data-summary-rfqs="{{ route('admin.reports.sourcing-summary.rfqs', ['show' => $show, 'from' => $from, 'to' => $to] + ($user !== null ? ['user' => $user->id] : ['people' => array_values((array) request()->query('people', []))])) }}">{{ number_format($value) }}</button>
@else
    {{ number_format($value) }}
@endif
