{{--
    Marketing · Productivity (see Admin\PerformanceReportController::
    marketingProductivity(), App\PerformanceReports::marketingProductivity()):
    for a month, each Business Development person's expected RFQs against
    the RFQs they closed in it, with the total. The expected count is their
    usual one, from their user page, unless the month was given its own.
    Whoever $canSet gives a month its own count here
    (updateMarketingProductivity()); a blank box shows the usual count
    faintly, and counts it.

    Expects: $rows (user, monthOnly, usual, expected, closed, achieved,
    left), $total, $month, $thisMonth, $latest, $canSet.
--}}
@extends('layouts.app')

@section('title', 'Marketing Productivity')

@section('content')
    @include('admin.reports.performance._nav')

    @php
        $monthLabel = \Carbon\CarbonImmutable::parse($month.'-01')->format('F Y');
        $percent = fn (?float $rate) => $rate === null ? '—' : number_format($rate, 2).'%';
        $failed = $errors->getBag('productivity');
    @endphp

    <div class="card mb-3">
        <form method="GET" action="{{ route('admin.reports.marketing-productivity') }}" class="ops-filters report-filters">
            <div class="ops-filters-head">
                <span class="ops-filters-title"><i class="bi bi-funnel"></i> Marketing productivity</span>
                @if (request()->has('month'))
                    <a href="{{ route('admin.reports.marketing-productivity') }}" class="ops-filters-clear"><i class="bi bi-x-circle"></i> Clear filters</a>
                @endif
            </div>
            <div class="ops-filter-row">
                <span class="ops-filter-label">Month</span>
                <input type="month" name="month" class="form-control form-control-sm w-auto" value="{{ $month }}" max="{{ $latest }}" aria-label="Month">
            </div>
            <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-arrow-repeat"></i> Show report</button>
        </form>
    </div>

    @if ($failed->has('month'))
        <div class="alert alert-danger">{{ $failed->first('month') }}</div>
    @endif

    <div class="card mb-3" data-marketing-productivity>
        <div class="card-header d-flex justify-content-between flex-wrap gap-2">
            <span>Expected vs closed RFQs · {{ $monthLabel }}</span>
            <span class="text-muted-soft small">
                @if ($month === $thisMonth)
                    This month so far
                @elseif ($month > $thisMonth)
                    A month still to come
                @else
                    The whole month
                @endif
            </span>
        </div>

        @if ($canSet)
            <form method="POST" action="{{ route('admin.reports.marketing-productivity.update') }}" id="productivityForm">
                @csrf
                @method('PUT')
                <input type="hidden" name="month" value="{{ $month }}">
        @endif

        <div class="table-responsive">
            <table class="table table-hover mb-0 report-table">
                <thead>
                    <tr>
                        <th>Business developer</th>
                        <th class="text-end">Expected RFQs</th>
                        <th class="text-end">Closed RFQs</th>
                        <th class="text-end">Achieved</th>
                        <th class="text-end">Still to close</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        @php
                            $person = $row['user'];
                            $field = 'expected.'.$person->id;
                            $shown = old('month') === $month ? old($field, $row['monthOnly']) : $row['monthOnly'];
                        @endphp
                        <tr>
                            <td class="text-nowrap">
                                <span class="d-inline-flex align-items-center gap-2">
                                    <x-avatar :user="$person" class="assignee-avatar" />
                                    <span class="fw-semibold">{{ $person->name }}</span>
                                    @if ($person->isDeactivated())
                                        <span class="badge badge-soft-secondary">Deactivated</span>
                                    @endif
                                </span>
                            </td>
                            <td class="text-end">
                                @if ($canSet)
                                    <input type="number" name="expected[{{ $person->id }}]" value="{{ $shown }}"
                                           min="0" max="{{ \App\Models\BdExpectedRfq::MAX_EXPECTED }}" step="1" inputmode="numeric"
                                           @if ($row['usual'] !== null) placeholder="{{ $row['usual'] }}" @endif
                                           class="form-control form-control-sm text-end ms-auto productivity-input d-print-none @if ($failed->has($field)) is-invalid @endif"
                                           aria-label="Expected RFQs for {{ $person->name }} in {{ $monthLabel }}">
                                    @if ($failed->has($field))
                                        <div class="invalid-feedback d-block">{{ $failed->first($field) }}</div>
                                    @endif
                                    <span class="d-none d-print-inline">{{ $row['expected'] ?? 'Not set' }}</span>
                                @elseif ($row['expected'] === null)
                                    <span class="text-muted-soft">Not set</span>
                                @else
                                    {{ number_format($row['expected']) }}
                                @endif
                                <div class="small text-muted-soft" data-expected-source>
                                    @if ($row['monthOnly'] !== null)
                                        This month only{{ $row['usual'] !== null ? ' · usual '.number_format($row['usual']) : '' }}
                                    @elseif ($row['usual'] !== null)
                                        Usual count
                                    @endif
                                </div>
                            </td>
                            <td class="text-end">{{ number_format($row['closed']) }}</td>
                            <td class="text-end">{{ $percent($row['achieved']) }}</td>
                            <td class="text-end">{{ $row['left'] === null ? '—' : number_format($row['left']) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="text-center text-muted-soft py-4">Nobody in Business Development to show.</td>
                        </tr>
                    @endforelse
                </tbody>
                <tfoot>
                    <tr class="report-total">
                        <th>Total</th>
                        <th class="text-end">{{ $total['expected'] === null ? '—' : number_format($total['expected']) }}</th>
                        <th class="text-end">{{ number_format($total['closed']) }}</th>
                        <th class="text-end">{{ $percent($total['achieved']) }}</th>
                        <th class="text-end">{{ $total['left'] === null ? '—' : number_format($total['left']) }}</th>
                    </tr>
                </tfoot>
            </table>
        </div>

        @if ($canSet)
                <div class="card-body border-top d-flex align-items-center justify-content-between flex-wrap gap-2 report-save">
                    <span class="small text-muted-soft">
                        A count typed here is for {{ $monthLabel }} only. Leave a box blank to use the person's usual count, shown faintly; set that on their user page.
                    </span>
                    @if ($rows->isNotEmpty())
                        <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-check2"></i> Save expected RFQs</button>
                    @endif
                </div>
            </form>
        @endif
    </div>

    @include('admin.reports.performance._how_counted', ['points' => [
        'Expected RFQs: the person\'s usual count a month, set on their user page (a change counts from that month on), unless the month was given a count of its own here. "Not set" means neither was given.',
        'Closed RFQs: the RFQs the person closed as Completed in the month, after the General Manager\'s approval, whenever the RFQ was created. An RFQ split into parts counts once, when its last part is closed.',
        'Achieved: closed RFQs ÷ expected RFQs × 100, to two decimal places. Still to close: expected RFQs − closed RFQs, never below 0.',
        'Total: every closed RFQ, and the expected counts set. Its Achieved and Still to close count only the people with an expected count, so RFQs closed by someone with none set don\'t count towards anyone else\'s.',
    ]])
@endsection
