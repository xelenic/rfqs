{{--
    The performance reports' tabs (Admin\PerformanceReportController), with
    Print — those the viewer can open: GM Rejections is a permission of its
    own (User::canViewGmRejections()), as is GMs Operations' Idle Time
    (User::canViewGmOperationsIdle()) — the General Manager's only ones.
--}}
@php
    $reports = auth()->user()->canViewPerformanceReports() ? [
        'admin.reports.sourcing-daily' => ['Sourcing · Daily', 'bi-calendar-day'],
        'admin.reports.sourcing-summary' => ['Sourcing · Summary', 'bi-clipboard-data'],
        'admin.reports.data-entry-daily' => ['Data Entry · Daily', 'bi-keyboard'],
        'admin.reports.data-entry-rejections' => ['Data Entry · Rejections', 'bi-x-octagon'],
        'admin.reports.sourcing-monthly' => ['Sourcing · Monthly', 'bi-calendar3'],
        'admin.reports.sourcing-kpi' => ['Sourcing · KPI', 'bi-speedometer2'],
        'admin.reports.procurement-evaluation' => ['Sourcing · Evaluation', 'bi-clipboard-check'],
        'admin.reports.marketing' => ['Marketing', 'bi-megaphone'],
        'admin.reports.marketing-productivity' => ['Marketing · Productivity', 'bi-graph-up-arrow'],
        'admin.reports.rfq-tracking' => ['RFQ Tracking Sheet', 'bi-table'],
    ] : [];

    if (auth()->user()->canViewGmRejections()) {
        $reports['admin.reports.gm-rejections'] = ['GM Rejections', 'bi-x-octagon'];
    }

    if (auth()->user()->canViewGmOperationsIdle()) {
        $reports['admin.reports.gm-operations-idle'] = ['Idle Time', 'bi-hourglass-split'];
    }
@endphp
<div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3 report-tabs">
    <ul class="nav nav-tabs flex-grow-1" aria-label="Performance reports">
        @foreach ($reports as $route => [$label, $icon])
            <li class="nav-item">
                <a href="{{ route($route) }}" @class(['nav-link', 'active' => request()->routeIs($route, $route.'.*')]) @if (request()->routeIs($route, $route.'.*')) aria-current="page" @endif>
                    <i class="bi {{ $icon }}"></i> {{ $label }}
                </a>
            </li>
        @endforeach
    </ul>
    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
</div>
