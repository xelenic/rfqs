{{--
    The GM Rejections report (see Admin\PerformanceReportController::
    gmRejections(), App\PerformanceReports::gmRejections()): each time the
    General Manager rejected an RFQ, or a part of one, back to GMs Operations
    in the range, latest first — who had submitted it, who rejected it, why,
    and where it is now. For the General Manager, Admin and HR
    Executive alone (User::canViewGmRejections()).

    Expects: $report (rows, rejections, rfqs, people), $everyone, $chosen,
    $from, $to, $operationsName and $managerName (what the two roles are
    called now).
--}}
@extends('layouts.app')

@section('title', 'GM Rejections Report')

@section('content')
    @include('admin.reports.performance._nav')

    @php
        $dayLabel = fn (string $day) => \Carbon\CarbonImmutable::parse($day)->format('M d, Y');

        // Where what was rejected is now: [label, tone] — the RFQ's own
        // status once it's stopped or closed, else the part's.
        $whereNow = function (\App\Models\Rfq $rfq, ?\App\Models\RfqAssignment $part) use ($operationsName, $managerName): array {
            return match (true) {
                $rfq->status === 'Completed' => ['Closed', 'success'],
                $rfq->status !== 'Pending' => [$rfq->status, 'secondary'],
                $part === null => ['Waiting to be assigned', 'secondary'],
                $part->isCancelled() => [\App\Models\Rfq::CANCELLED, 'secondary'],
                $part->isOnHold() => [\App\Models\Rfq::ON_HOLD, 'secondary'],
                $part->isAwaitingGmAssistant() => ["Still with {$operationsName}", 'danger'],
                $part->isAwaitingGmApproval() => ["Back with {$managerName}", 'primary'],
                $part->finalized_at !== null => $part->stageAfterFinalize(),
                default => [$part->progressLabel(), 'info'],
            };
        };
    @endphp

    <div class="card mb-3">
        <form method="GET" action="{{ route('admin.reports.gm-rejections') }}" class="ops-filters report-filters">
            <div class="ops-filters-head">
                <span class="ops-filters-title"><i class="bi bi-funnel"></i> RFQs rejected by {{ $managerName }} to {{ $operationsName }}</span>
                @if (request()->hasAny(['people', 'from', 'to']))
                    <a href="{{ route('admin.reports.gm-rejections') }}" class="ops-filters-clear"><i class="bi bi-x-circle"></i> Clear filters</a>
                @endif
            </div>
            @include('admin.reports.performance._people_filter', ['role' => $operationsName])
            @include('admin.reports.performance._day_range')
            <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-arrow-repeat"></i> Show report</button>
        </form>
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
                        <th>Rejected on</th>
                        <th>RFQ</th>
                        <th>Submitted by</th>
                        <th>Rejected by</th>
                        <th>Reason</th>
                        <th>Now</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($report['rows'] as $row)
                        <tr>
                            <td class="text-nowrap">{{ $row['at']->toBusinessTimezone()->format('M d, Y g:i A') }}</td>
                            <td>
                                @can('rfqs.view')
                                    <a href="{{ $row['rfq']->detailsUrl($row['part']) }}" class="fw-semibold text-nowrap">{{ $row['label'] }}</a>
                                @else
                                    <span class="fw-semibold text-nowrap">{{ $row['label'] }}</span>
                                @endcan
                                <div class="text-muted-soft small">{{ collect([$row['rfq']->wc_number, $row['rfq']->subject])->filter()->join(' · ') }}</div>
                            </td>
                            <td>{{ $row['submitters']->pluck('name')->join(', ') ?: '—' }}</td>
                            <td>{{ $row['rejectedBy']?->name ?? '—' }}</td>
                            <td style="min-width: 220px; white-space: pre-line; overflow-wrap: anywhere;">{{ $row['reason'] ?? '—' }}</td>
                            <td>
                                @foreach ($row['parts']->map(fn ($part) => $whereNow($row['rfq'], $part))->unique(fn (array $now) => $now[0]) as [$nowLabel, $nowTone])
                                    <span class="badge badge-soft-{{ $nowTone }}">{{ $nowLabel }}</span>
                                @endforeach
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-center text-muted-soft py-4">No RFQs were rejected to {{ $operationsName }} in these dates.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @include('admin.reports.performance._how_counted', ['points' => [
        "Each line is one time {$managerName} rejected an RFQ, or one part of it, back to {$operationsName}. An RFQ rejected twice has two lines.",
        'Rejections only: a Return for changes isn\'t in this report, nor is anything sent back to another role.',
        "Submitted by: who in {$operationsName} had submitted it before it was rejected.",
        'Now: where it is today.',
        'Reason: as it was given on the RFQ. There\'s none to show if that comment has since been deleted.',
    ]])
@endsection
