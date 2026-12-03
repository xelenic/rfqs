{{--
    The Marketing report (see Admin\PerformanceReportController::marketing(),
    App\PerformanceReports::marketing()): for each person in Business
    Development picked, the RFQs they created in the range and how those
    stand now — completed, still open, cancelled — with the share completed
    and their items. The total at the bottom.

    Expects: $report (rows, total), $everyone, $chosen, $from, $to, $sort,
    $descending.
--}}
@extends('layouts.app')

@section('title', 'Marketing Report')

@section('content')
    @include('admin.reports.performance._nav')

    @php
        $dayLabel = fn (string $day) => \Carbon\CarbonImmutable::parse($day)->format('M d, Y');
        $percent = fn (float $rate) => number_format($rate, 2).'%';
    @endphp

    <div class="card mb-3">
        <form method="GET" action="{{ route('admin.reports.marketing') }}" class="ops-filters report-filters">
            <input type="hidden" name="sort" value="{{ $sort }}">
            <input type="hidden" name="dir" value="{{ $descending ? 'desc' : 'asc' }}">
            <div class="ops-filters-head">
                <span class="ops-filters-title"><i class="bi bi-funnel"></i> Marketing report</span>
                @if (request()->hasAny(['people', 'from', 'to']))
                    <a href="{{ route('admin.reports.marketing') }}" class="ops-filters-clear"><i class="bi bi-x-circle"></i> Clear filters</a>
                @endif
            </div>
            @include('admin.reports.performance._people_filter', ['role' => 'Business Development'])
            @include('admin.reports.performance._day_range')
            <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-arrow-repeat"></i> Show report</button>
        </form>
    </div>

    <div class="card mb-3">
        <div class="card-header d-flex justify-content-between flex-wrap gap-2">
            <span>RFQs created {{ $from === $to ? 'on '.$dayLabel($from) : $dayLabel($from).' – '.$dayLabel($to) }}</span>
            <span class="text-muted-soft small">How they stand now</span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover mb-0 report-table">
                <thead>
                    <tr>
                        @include('admin.reports.performance._sort_th', ['key' => 'name', 'label' => 'Business developer'])
                        @include('admin.reports.performance._sort_th', ['key' => 'rfqs', 'label' => 'Total RFQs created', 'class' => 'text-end'])
                        @include('admin.reports.performance._sort_th', ['key' => 'completed', 'label' => 'Completed RFQs', 'class' => 'text-end'])
                        <th class="text-end">Still open</th>
                        <th class="text-end">Cancelled</th>
                        <th class="text-end">Completed rate</th>
                        <th class="text-end">Total items</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($report['rows'] as $row)
                        <tr>
                            <td class="fw-semibold text-nowrap">
                                {{ $row['user']->name }}
                                @if ($row['user']->isDeactivated())
                                    <span class="badge badge-soft-secondary ms-1">Deactivated</span>
                                @endif
                            </td>
                            <td class="text-end">{{ number_format($row['total']) }}</td>
                            <td class="text-end">{{ number_format($row['completed']) }}</td>
                            <td class="text-end">{{ number_format($row['open']) }}</td>
                            <td class="text-end">{{ number_format($row['cancelled']) }}</td>
                            <td class="text-end">{{ $percent($row['rate']) }}</td>
                            <td class="text-end">{{ number_format($row['items']) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center text-muted-soft py-4">Nobody in Business Development to show.</td>
                        </tr>
                    @endforelse
                </tbody>
                <tfoot>
                    <tr class="report-total">
                        <th>Total</th>
                        <th class="text-end">{{ number_format($report['total']['total']) }}</th>
                        <th class="text-end">{{ number_format($report['total']['completed']) }}</th>
                        <th class="text-end">{{ number_format($report['total']['open']) }}</th>
                        <th class="text-end">{{ number_format($report['total']['cancelled']) }}</th>
                        <th class="text-end">{{ $percent($report['total']['rate']) }}</th>
                        <th class="text-end">{{ number_format($report['total']['items']) }}</th>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>

    @include('admin.reports.performance._how_counted', ['points' => [
        'Total RFQs created: the RFQs each person created in the dates picked, by the day they were created. RFQs an Admin created aren\'t in this report.',
        'Completed RFQs: those of them closed (Completed) now, whenever they were closed. Still open: those still pending or on hold. Cancelled: those cancelled.',
        'Completed rate: completed as a percentage of the total created, to two decimal places; 0 when they created none.',
        'Total items: the number of items of the RFQs they created.',
    ]])
@endsection
