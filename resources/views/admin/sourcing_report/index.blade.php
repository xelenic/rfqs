{{--
    A Sourcing member's Daily RFQ Report (SourcingReportController::index()):
    their own RFQs received, completed, overdue and rejected — for the days
    they pick, today by default — as totals, then a row a day with each
    figure's RFQs, and as an Excel workbook. Worked out by
    App\PerformanceReports::sourcingDayReport().

    Expects: $report (days, total), $numbers (RFQ id => number), $from, $to,
    $clamped.
--}}
@extends('layouts.app')

@section('title', 'Daily RFQ Report')

@php
    $figures = \App\Http\Controllers\Admin\SourcingReportController::FIGURES;
    $dayLabel = fn (string $day) => \Carbon\CarbonImmutable::parse($day)->format('d-m-Y');
    $isRange = $from !== $to;
    $tones = ['received' => 'primary', 'completed' => 'success', 'overdue' => 'warning', 'rejected' => 'danger'];
    $icons = ['received' => 'bi-inbox', 'completed' => 'bi-check2-circle', 'overdue' => 'bi-alarm', 'rejected' => 'bi-x-octagon'];
@endphp

@section('content')
    <div class="card mb-3">
        <form method="GET" action="{{ route('admin.sourcing-report.index') }}" class="ops-filters report-filters">
            <div class="ops-filters-head">
                <span class="ops-filters-title"><i class="bi bi-file-earmark-bar-graph"></i> Your daily RFQ report</span>
                @if (request()->hasAny(['from', 'to']))
                    <a href="{{ route('admin.sourcing-report.index') }}" class="ops-filters-clear"><i class="bi bi-x-circle"></i> Back to today</a>
                @endif
            </div>
            @include('admin.reports.performance._day_range')
            <div class="d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-arrow-repeat"></i> Show report</button>
                <a href="{{ route('admin.sourcing-report.export', ['from' => $from, 'to' => $to]) }}" class="btn btn-sm btn-outline-secondary" data-download-report>
                    <i class="bi bi-file-earmark-excel"></i> Download Excel
                </a>
            </div>
        </form>
    </div>

    @if ($clamped)
        <div class="alert alert-info small"><i class="bi bi-info-circle"></i> The report covers up to {{ \App\PerformanceReports::MAX_DAYS }} days — showing {{ $dayLabel($from) }} to {{ $dayLabel($to) }}.</div>
    @endif

    <div class="card mb-3" data-report-total>
        <div class="card-header">{{ $isRange ? $dayLabel($from).' to '.$dayLabel($to) : $dayLabel($from) }}</div>
        <div class="card-body">
            <div class="today-tiles is-row">
                @foreach ($figures as $key => [$heading, $totalLabel, $hint])
                    <div class="today-tile tone-{{ $tones[$key] }}" data-total="{{ $key }}" title="{{ $hint }}">
                        <span class="today-tile-icon"><i class="bi {{ $icons[$key] }}"></i></span>
                        <span class="today-tile-value">{{ number_format($report['total'][$key]) }}</span>
                        <span class="today-tile-label">{{ $totalLabel }}</span>
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header">Day by day</div>
        <div class="table-responsive">
            <table class="table table-hover mb-0 report-table" data-report-days>
                <thead>
                    <tr>
                        <th>Date</th>
                        @foreach ($figures as $key => [$heading, $totalLabel, $hint])
                            <th class="text-end" title="{{ $hint }}">{{ $heading }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse ($report['days'] as $day)
                        <tr data-day="{{ $day['date'] }}">
                            <td class="fw-semibold text-nowrap">{{ $dayLabel($day['date']) }} <span class="text-muted-soft small fw-normal">{{ \Carbon\CarbonImmutable::parse($day['date'])->format('D') }}</span></td>
                            @foreach ($figures as $key => $figure)
                                <td class="text-end" data-figure="{{ $key }}">
                                    <div class="fw-semibold">{{ number_format($day[$key]) }}</div>
                                    @if ($day['ids'][$key]->isNotEmpty())
                                        <div class="small text-muted-soft">
                                            @foreach ($day['ids'][$key] as $rfqId)
                                                <a href="{{ route('admin.rfqs.show', $rfqId) }}" class="text-nowrap">{{ $numbers[$rfqId] ?? '' }}</a>@if (! $loop->last), @endif
                                            @endforeach
                                        </div>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ count($figures) + 1 }}" class="text-center text-muted-soft py-4">Nothing in these days — none of them was a working day for you.</td>
                        </tr>
                    @endforelse
                </tbody>
                @if ($report['days']->count() > 1)
                    <tfoot>
                        <tr>
                            <th>Total <span class="text-muted-soft small fw-normal">(each RFQ once)</span></th>
                            @foreach ($figures as $key => $figure)
                                <th class="text-end" data-total-cell="{{ $key }}">{{ number_format($report['total'][$key]) }}</th>
                            @endforeach
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
    </div>

    @include('admin.reports.performance._how_counted', ['points' => [
        ...array_map(fn (array $figure) => "{$figure[0]}: {$figure[2]}", array_values($figures)),
        'Each day counts an RFQ once in a figure, however many of its parts are yours. The total counts it once across all the days.',
        'These are counted the same way as the Sourcing KPI report, so a month of days adds up to your row there.',
    ]])
@endsection
