{{--
    The Data Entry Rejections report (see Admin\PerformanceReportController::
    dataEntryRejections(), App\PerformanceReports::dataEntryRejections()):
    each time a Sourcing member rejected a part to Data Entry for an error in
    what was entered, in the range, latest first — who had entered it, who
    rejected it, why, and where it is now. Above it, the RFQs rejected, the
    RFQs Data Entry completed, and the one as a percentage of the other, as on
    the GM Rejections report.

    Expects: $report (rows, rejections, rfqs, completed, rate, people), $everyone, $chosen,
    $from and $to.
--}}
@extends('layouts.app')

@section('title', 'Data Entry Rejections Report')

@section('content')
    @include('admin.reports.performance._nav')

    @php
        $dayLabel = fn (string $day) => \Carbon\CarbonImmutable::parse($day)->format('M d, Y');

        // Where what was rejected is now: [label, tone] — the RFQ's own
        // status once it's stopped or closed, else the part's.
        $whereNow = function (\App\Models\Rfq $rfq, ?\App\Models\RfqAssignment $part): array {
            return match (true) {
                $rfq->status === 'Completed' => ['Closed', 'success'],
                $rfq->status !== 'Pending' => [$rfq->status, 'secondary'],
                $part === null => ['Waiting to be assigned', 'secondary'],
                $part->isCancelled() => [\App\Models\Rfq::CANCELLED, 'secondary'],
                $part->isOnHold() => [\App\Models\Rfq::ON_HOLD, 'secondary'],
                $part->isRejectedBySourcing() => ['Still with Data Entry', 'danger'],
                $part->isAwaitingFinalize() => ['Back with Sourcing', 'primary'],
                $part->finalized_at !== null => $part->stageAfterFinalize(),
                default => [$part->progressLabel(), 'info'],
            };
        };
    @endphp

    <div class="card mb-3">
        <form method="GET" action="{{ route('admin.reports.data-entry-rejections') }}" class="ops-filters report-filters">
            <div class="ops-filters-head">
                <span class="ops-filters-title"><i class="bi bi-funnel"></i> RFQs rejected by Sourcing to Data Entry</span>
                @if (request()->hasAny(['people', 'from', 'to']))
                    <a href="{{ route('admin.reports.data-entry-rejections') }}" class="ops-filters-clear"><i class="bi bi-x-circle"></i> Clear filters</a>
                @endif
            </div>
            @include('admin.reports.performance._people_filter', ['role' => 'Data Entry'])
            @include('admin.reports.performance._day_range')
            <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-arrow-repeat"></i> Show report</button>
        </form>
    </div>

    <div class="row g-3 mb-3">
        @foreach ([
            ['Total rejected RFQs', number_format($report['rfqs']), $report['rejections'] > $report['rfqs'] ? "Rejected {$report['rejections']} times in all" : 'In the selected dates', 'bi-x-octagon', 'danger'],
            ['RFQs completed by Data Entry', number_format($report['completed']), 'Sent to finalize in the selected dates', 'bi-check2-circle', 'success'],
            ['RFQ rejection percentage', $report['rate'] === null ? '—' : number_format($report['rate'], 2).'%', $report['rate'] === null ? 'No RFQs completed in these dates' : number_format($report['rfqs']).' ÷ '.number_format($report['completed']).' × 100', 'bi-percent', 'warning'],
        ] as [$figureLabel, $figure, $figureCaption, $figureIcon, $figureTone])
            <div class="col-12 col-md-4">
                <div class="stat-card kpi-card h-100">
                    <div class="kpi-card-head">
                        <span class="stat-label">{{ $figureLabel }}</span>
                        <span class="stat-icon stat-icon-{{ $figureTone }}"><i class="bi {{ $figureIcon }}"></i></span>
                    </div>
                    <div class="stat-value">{{ $figure }}</div>
                    <div class="stat-caption">{{ $figureCaption }}</div>
                </div>
            </div>
        @endforeach
    </div>

    <div class="card mb-3">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <span>
                Rejected {{ $from === $to ? 'on '.$dayLabel($from) : $dayLabel($from).' – '.$dayLabel($to) }}
                <span class="text-muted-soft small fw-normal">{{ trans_choice('1 rejection|:count rejections', $report['rejections'], ['count' => number_format($report['rejections'])]) }} of {{ trans_choice('1 RFQ|:count RFQs', $report['rfqs'], ['count' => number_format($report['rfqs'])]) }}</span>
            </span>
            {{-- Each person's, most first. --}}
            <span class="d-flex flex-wrap gap-1">
                @foreach ($report['people'] as $person)
                    <span class="badge badge-soft-secondary">{{ $person['user']->name }}: {{ number_format($person['count']) }}</span>
                @endforeach
            </span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover mb-0 report-table">
                <thead>
                    <tr>
                        <th>RFQ number</th>
                        <th>Customer code</th>
                        <th>Rejection reason</th>
                        <th>Rejected on</th>
                        <th>Data Entry by</th>
                        <th>Rejected by</th>
                        <th>Now</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($report['rows'] as $row)
                        @php [$nowLabel, $nowTone] = $whereNow($row['rfq'], $row['now']); @endphp
                        <tr>
                            <td>
                                @can('rfqs.view')
                                    <a href="{{ $row['rfq']->detailsUrl($row['part']) }}" class="fw-semibold text-nowrap">{{ $row['label'] }}</a>
                                @else
                                    <span class="fw-semibold text-nowrap">{{ $row['label'] }}</span>
                                @endcan
                                <div class="text-muted-soft small">{{ $row['rfq']->subject }}</div>
                            </td>
                            {{-- The customer's code is the RFQ's WC number. --}}
                            <td class="text-nowrap">{{ $row['rfq']->wc_number ?: '—' }}</td>
                            <td style="min-width: 220px; white-space: pre-line; overflow-wrap: anywhere;">{{ $row['reason'] }}</td>
                            <td class="text-nowrap">{{ $row['at']->toBusinessTimezone()->format('M d, Y g:i A') }}</td>
                            <td>{{ $row['person']?->name ?? '—' }}</td>
                            <td>{{ $row['rejectedBy']?->name ?? '—' }}</td>
                            <td><span class="badge badge-soft-{{ $nowTone }}">{{ $nowLabel }}</span></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center text-muted-soft py-4">No RFQs were rejected to Data Entry in these dates.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @include('admin.reports.performance._how_counted', ['points' => [
        'Each line is one time a Sourcing member rejected an RFQ, or one part of it, because of an error in the data entry. One rejected twice has two lines.',
        'Rejections only: Return to Data Entry isn\'t counted as an error, nor is anything a reviewer sent back.',
        'Total rejected RFQs: each RFQ once, however many times or parts of it were rejected in the selected dates.',
        'Rejection percentage: rejected RFQs ÷ RFQs completed by Data Entry × 100, for the people picked. Completed means sent to finalize in the same dates. One still being corrected isn\'t completed yet, so it can be over 100%.',
        'Data Entry by: who had sent it to finalize before it was rejected.',
        'Customer code: the RFQ\'s WC number.',
        'Now: where it is today.',
    ]])
@endsection
