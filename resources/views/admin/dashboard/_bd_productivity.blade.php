{{--
    A Business Development person's Productivity card
    (DashboardController::businessDevelopmentProductivity()): this month's
    expected RFQs — set by an Admin on Reports → Marketing · Productivity —
    against the RFQs they've closed, and a bar chart of the months before,
    with its table twin.

    Expects: $productivity (thisMonth, months: "Y-m" => expected, closed,
    achieved, left).
--}}
@php
    $now = $productivity['thisMonth'];
    $monthName = fn (string $month) => \Carbon\CarbonImmutable::parse($month.'-01')->format('M Y');
    $percent = fn (?float $rate) => $rate === null ? '—' : number_format($rate, 2).'%';
    $months = $productivity['months'];
    $tiles = [
        ['key' => 'expected', 'value' => $now['expected'] === null ? 'Not set' : number_format($now['expected']), 'label' => 'Expected this month', 'icon' => 'bi-bullseye', 'tone' => 'primary',
            'note' => $now['expected'] === null ? 'Not set for you yet' : null],
        ['key' => 'closed', 'value' => number_format($now['closed']), 'label' => 'Closed this month', 'icon' => 'bi-check2-circle', 'tone' => 'success', 'note' => null],
        ['key' => 'achieved', 'value' => $percent($now['achieved']), 'label' => 'Achieved', 'icon' => 'bi-graph-up-arrow', 'tone' => 'violet', 'note' => null],
        ['key' => 'left', 'value' => $now['left'] === null ? '—' : number_format($now['left']), 'label' => 'Still to close', 'icon' => 'bi-hourglass-split',
            'tone' => ($now['left'] ?? 0) > 0 ? 'warning' : 'secondary', 'note' => null],
    ];
    $chart = [
        'kind' => 'bar',
        'labels' => array_map($monthName, array_keys($months)),
        'series' => [
            ['key' => 'expected', 'label' => 'Expected', 'tone' => 'pending'],
            ['key' => 'closed', 'label' => 'Closed', 'tone' => 'completed'],
        ],
        'expected' => array_values(array_column($months, 'expected')),
        'closed' => array_values(array_column($months, 'closed')),
        'nullLabel' => 'Not set',
        'emptyText' => 'No expected RFQs set, and no RFQs closed, in these months.',
    ];
@endphp
<div class="card mb-4" data-bd-productivity>
    <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
        <span><i class="bi bi-graph-up-arrow"></i> Productivity</span>
        <span class="text-muted-soft small fw-normal">Expected RFQs vs RFQs you closed</span>
    </div>
    <div class="card-body">
        <div class="today-tiles is-row mb-4">
            @foreach ($tiles as $tile)
                <div class="today-tile tone-{{ $tile['tone'] }}" data-productivity-tile="{{ $tile['key'] }}">
                    <span class="today-tile-icon"><i class="bi {{ $tile['icon'] }}"></i></span>
                    <span class="today-tile-value">{{ $tile['value'] }}</span>
                    <span class="today-tile-label">{{ $tile['label'] }}</span>
                    @if ($tile['note'])
                        <span class="today-tile-note">{{ $tile['note'] }}</span>
                    @endif
                </div>
            @endforeach
        </div>

        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
            <span class="fw-semibold small">Last {{ count($months) }} months</span>
            <button type="button" class="btn btn-sm btn-outline-secondary js-toggle-table"
                    data-target="bdProductivityTable" data-chart-target="bdProductivityChart">
                <i class="bi bi-table"></i> View as table
            </button>
        </div>

        <div id="bdProductivityChart" class="rfq-chart" data-chart="{{ json_encode($chart) }}"></div>

        <div id="bdProductivityTable" class="table-responsive d-none">
            <table class="table table-sm mb-0">
                <thead>
                    <tr>
                        <th>Month</th>
                        <th class="text-end">Expected</th>
                        <th class="text-end">Closed</th>
                        <th class="text-end">Achieved</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($months as $month => $figures)
                        <tr>
                            <td>{{ $monthName($month) }}</td>
                            <td class="text-end">{{ $figures['expected'] === null ? 'Not set' : number_format($figures['expected']) }}</td>
                            <td class="text-end">{{ number_format($figures['closed']) }}</td>
                            <td class="text-end">{{ $percent($figures['achieved']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <p class="small text-muted-soft mb-0 mt-3">
            Closed: the RFQs you closed as Completed in the month, whenever they were created. Achieved: closed ÷ expected × 100.
        </p>
    </div>
</div>
