{{--
    What's behind one value of a Sourcing member's Procurement Evaluation —
    the popup opened by clicking it (#evaluationDetailsModal on
    procurement_evaluation, filled by public/js/admin.js from
    Admin\PerformanceReportController::procurementEvaluationDetails()).
    The value (and its rating), how it's worked out — the other items in a
    sum open in this popup — then what's behind it: the month's days for a,
    b, g and k; for the rest, one line an RFQ with its parts in the figure
    and where each is now. Counted as the form counts it, so each list adds
    up to its value; a figure entered by hand says so, with the system's own.

    Expects: $item (the form's letter), $evaluation
    (PerformanceReports::procurementEvaluation()), $days and $rows (the
    days, and the RFQs in the figure), $person, $month, $monthLabel,
    $thisMonth.
--}}
@php
    $items = \App\Models\ProcurementEvaluation::ITEMS;
    $row = $evaluation['row'];
    $ratings = $evaluation['ratings'];
    $isEntered = fn (string $key) => in_array($key, $row['entered'], true);
    $count = fn (int|float $figure) => number_format($figure);
    $percent = fn (float $rate) => number_format($rate, 2).'%';
    $at = fn ($time) => $time?->toBusinessTimezone()->format('M d, Y g:i A');
    $duration = fn (int $seconds) => \App\Models\Setting::durationLabel($seconds);
    $signed = fn (int $figure) => $figure > 0 ? '+'.number_format($figure) : ($figure < 0 ? '−'.number_format(abs($figure)) : '0');
    $isDays = in_array($item, ['a', 'b', 'g', 'k'], true);
    $isOngoing = $month === $thisMonth;

    // Another item's value, opening its own details in this popup.
    $open = fn (string $letter, string $text) => '<button type="button" class="btn btn-link p-0 idle-breakdown-link fw-semibold" title="See '.e($letter).'. '.e($items[$letter]).'"'
        .' data-evaluation-details-title="'.e($letter.'. '.$items[$letter]).'"'
        .' data-evaluation-details="'.e(route('admin.reports.procurement-evaluation.details', ['person' => $person->id, 'month' => $month, 'item' => $letter])).'">'
        .e($text).' <span class="evaluation-letter">('.e($letter).')</span></button>';

    [$value, $rating, $enteredKey] = match ($item) {
        'a' => [$count($row['days']).' days', false, 'days'],
        'b' => [$count($row['expected']).' RFQs', false, null],
        'c' => [$count($row['received']).' RFQs', false, null],
        'd' => [$count($row['completed']).' RFQs', false, null],
        'e' => [$row['expected'] === 0 ? '—' : $percent($row['rateOfExpected']), $ratings['rateOfExpected'], null],
        'f' => [$row['received'] === 0 ? '—' : $percent($row['rateOfReceived']), $ratings['rateOfReceived'], null],
        'g' => [number_format($row['callsPerDay'], 2).' calls a day', $ratings['callsPerDay'], 'callsPerDay'],
        'h' => [$count($row['won']).' RFQs', false, 'won'],
        'i' => [$row['completed'] === 0 && ! $isEntered('winRate') ? '—' : $percent($row['winRate']), $ratings['winRate'], 'winRate'],
        'j' => [$evaluation['averageHours'] === null ? '—' : number_format($evaluation['averageHours'], 2).' hours', $ratings['average'], null],
        'k' => [$count($row['unattendedCalls']).' calls', false, 'unattendedCalls'],
        'l' => [$count($row['items']).' items', false, null],
        'm' => [$count($row['rejected']).' RFQs', false, null],
        'n' => [$count($row['overdue']).' RFQs', false, null],
        'o' => [$signed($row['targetExceeded']).' RFQs', false, null],
    };
    $entered = $enteredKey !== null && $isEntered($enteredKey);

    // The finalized parts' working times, for item j's average.
    $finalizedSeconds = $rows->flatMap(fn (array $rfqRow) => $rfqRow['parts']->pluck('seconds'))->filter(fn ($seconds) => $seconds !== null);

    // How it's worked out, as HTML (each part escaped).
    $sum = match ($item) {
        'a' => e($count($row['system']['days']).' of the '.$days->where('kind', '!=', 'later')->count().' days of '.$monthLabel.($isOngoing ? ' so far' : '').' were working days for '.$person->name.'.'),
        'b' => $row['segments'] === []
            ? 'No working days, so no RFQs were expected.'
            : e(collect($row['segments'])->map(fn (array $segment) => trans_choice('1 day|:count days', $segment['days']).' × '.$segment['rate'].' ('.$segment['label'].')')->join(' + ').' = '.$count($row['expected']).' RFQs expected.'),
        'c' => e('The '.trans_choice('1 RFQ|:count RFQs', $row['received'], ['count' => $count($row['received'])]).' below reached them in '.$monthLabel.'.'),
        'd' => e('They finalized the '.trans_choice('1 RFQ|:count RFQs', $row['completed'], ['count' => $count($row['completed'])]).' below in '.$monthLabel.'.'),
        'e' => $open('d', $count($row['completed']).' completed').' ÷ '.$open('b', $count($row['expected']).' expected').' × 100 = <strong>'.e($value).'</strong>',
        'f' => $open('d', $count($row['completed']).' completed').' ÷ '.$open('c', $count($row['received']).' received').' × 100 = <strong>'.e($value).'</strong>',
        'g' => e($count($row['successfulCalls']).' successful supplier calls').' ÷ '.$open('a', $count($row['days']).' working days').' = <strong>'.e(number_format($row['system']['callsPerDay'], 2)).'</strong> calls a day',
        'h' => e('The General Manager approved '.trans_choice('1 RFQ|:count RFQs', $row['system']['won'], ['count' => $count($row['system']['won'])]).' they finalized, in '.$monthLabel.'.'),
        'i' => $open('h', $count($row['won']).' won').' ÷ '.$open('d', $count($row['completed']).' completed').' × 100 = <strong>'.e($percent($row['system']['winRate'])).'</strong>',
        'j' => $finalizedSeconds->isEmpty()
            ? 'They finalized nothing in '.e($monthLabel).', so there\'s no average.'
            : e($duration((int) $finalizedSeconds->sum()).' of working time ÷ '.trans_choice('1 part|:count parts', $finalizedSeconds->count(), ['count' => $finalizedSeconds->count()]).' finalized = ').'<strong>'.e($value).'</strong>',
        'k' => e($count($row['system']['unattendedCalls']).' unattended calls from suppliers, as they entered them for the days below.'),
        'l' => $rows->count() > 1 && $rows->count() <= 15
            ? e($rows->map(fn (array $rfqRow) => $count($rfqRow['items']))->join(' + ').' = ').'<strong>'.e($count($row['items'])).'</strong> items, of the '.$open('c', $count($row['received']).' RFQs received')
            : e($count($row['items']).' items, of the ').$open('c', $count($row['received']).' RFQs received'),
        'm' => e('A reviewer rejected '.trans_choice('1 RFQ|:count RFQs', $row['rejected'], ['count' => $count($row['rejected'])]).' back to them in '.$monthLabel.'.'),
        'n' => e(trans_choice('1 RFQ|:count RFQs', $row['overdue'], ['count' => $count($row['overdue'])]).' went over Sourcing\'s target with them in '.$monthLabel.'.'),
        'o' => '('.$open('d', $count($row['completed']).' completed').' − '.$open('n', $count($row['overdue']).' overdue').') − '.$open('b', $count($row['expected']).' expected').' = <strong>'.e($signed($row['targetExceeded'])).'</strong>',
    };

    $kinds = [
        'working' => ['Working day', 'success'],
        'holiday' => ['Company holiday', 'primary'],
        'off' => ['Day off', 'secondary'],
        'leave' => ['On leave', 'info'],
        'before' => ['Before they joined', 'secondary'],
        'after' => ['Deactivated', 'secondary'],
        'later' => ['Later in the month', 'secondary'],
    ];

    // The RFQ table's own columns for the item: key => heading.
    $columns = match ($item) {
        'c', 'l' => ['received' => 'Received'],
        'd', 'e', 'j' => ['received' => 'Received', 'finalized' => 'Finalized', 'time' => 'Working time'],
        'f' => ['received' => 'Received', 'finalized' => 'Finalized'],
        'h', 'i' => ['finalized' => 'Finalized', 'won' => 'GM approved'],
        'm' => ['rejected' => 'Rejected', 'by' => 'Rejected by', 'reason' => 'Reason'],
        'n' => ['taken' => 'Sourcing time', 'target' => 'Target', 'finished' => 'Finished'],
        'o' => ['finalized' => 'Finalized', 'overdue' => 'Over target'],
        default => [],
    };
    $anySplit = $rows->contains(fn (array $rfqRow) => $rfqRow['rfq']->isSplit());
    $width = 4 + ($anySplit ? 1 : 0) + count($columns) + 1;
    $notIn = fn ($time) => '<span class="text-muted-soft">'.e($at($time)).' · not in '.e($monthLabel).'</span>';
@endphp

<div class="evaluation-details-popup" data-breakdown-title="{{ $item }}. {{ $items[$item] }}" data-evaluation-details-item="{{ $item }}">
    <div class="mb-3">
        <div class="fw-semibold">{{ $person->name }}</div>
        <div class="text-muted-soft small">{{ $monthLabel }}{{ $isOngoing ? ', to '.\Carbon\CarbonImmutable::parse($evaluation['lastDay'])->format('M d, Y').' (the month isn\'t over yet)' : '' }}</div>
    </div>

    <div class="idle-sum mb-3" data-evaluation-details-sum>
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div>
                <div class="small text-muted-soft">{{ $item }}. {{ $items[$item] }}</div>
                <div class="fs-4 fw-bold" data-evaluation-details-value>{{ $value }}</div>
            </div>
            @if ($rating !== false)
                <div>@include('admin.reports.performance._evaluation_rating', ['level' => $rating])</div>
            @endif
        </div>
        <div class="mt-2">{!! $sum !!}</div>
        @if ($entered)
            <div class="mt-2 small" data-evaluation-details-entered>
                <i class="bi bi-pencil"></i> The form uses <strong>{{ $value }}</strong>, entered by hand. The system's own is above{{ $isDays || $rows->isNotEmpty() ? ', with what it counted below' : '' }}.
            </div>
        @endif
    </div>

    @if ($isDays)
        @php
            $showsExpected = $item === 'b';
            $showsCalls = in_array($item, ['g', 'k'], true);
            $callsKey = $item === 'g' ? 'successful' : 'unattended';
        @endphp
        <div class="table-responsive">
            <table class="table table-sm mb-0 report-table" data-evaluation-days>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Day</th>
                        <th>Counted as</th>
                        @if ($showsExpected)
                            <th class="text-end summary-rfqs-focus">Expected RFQs</th>
                        @endif
                        @if ($showsCalls)
                            <th class="text-end summary-rfqs-focus">{{ $item === 'g' ? 'Successful calls' : 'Unattended calls' }}</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($days as $day)
                        @php
                            [$kindLabel, $kindTone] = $kinds[$day['kind']];
                            $date = \Carbon\CarbonImmutable::parse($day['date']);
                        @endphp
                        <tr data-evaluation-day="{{ $day['date'] }}" @class(['text-muted-soft' => $day['kind'] !== 'working'])>
                            <td class="text-nowrap">{{ $date->format('M d, Y') }}</td>
                            <td>{{ $date->format('l') }}</td>
                            <td>
                                <span class="badge badge-soft-{{ $kindTone }}">{{ $kindLabel }}</span>
                                @if ($day['holiday'])
                                    <span class="small">{{ $day['holiday'] }}</span>
                                @endif
                            </td>
                            @if ($showsExpected)
                                <td class="text-end summary-rfqs-focus">
                                    @if ($day['rate'] !== null)
                                        <span class="fw-semibold">{{ $day['rate'] }}</span>
                                        <div class="small text-muted-soft">{{ $day['tier'] }}</div>
                                    @else
                                        —
                                    @endif
                                </td>
                            @endif
                            @if ($showsCalls)
                                <td class="text-end summary-rfqs-focus fw-semibold">{{ $day[$callsKey] === null ? '—' : number_format($day[$callsKey]) }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="report-total">
                        <th colspan="3">{{ trans_choice('1 working day|:count working days', $row['system']['days'], ['count' => $count($row['system']['days'])]) }}</th>
                        @if ($showsExpected)
                            <th class="text-end summary-rfqs-focus">{{ $count($row['expected']) }}</th>
                        @endif
                        @if ($showsCalls)
                            <th class="text-end summary-rfqs-focus">{{ $count((int) $days->sum($callsKey)) }}</th>
                        @endif
                    </tr>
                </tfoot>
            </table>
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-sm mb-0 report-table summary-rfqs-table" data-evaluation-rfqs>
                <thead>
                    <tr>
                        <th>RFQ number</th>
                        <th>Customer code</th>
                        <th>Priority</th>
                        <th class="text-end {{ $item === 'l' ? 'summary-rfqs-focus' : '' }}">Items</th>
                        @if ($anySplit)
                            <th>Part</th>
                        @endif
                        @foreach ($columns as $key => $heading)
                            <th @class(['text-nowrap', 'text-end' => in_array($key, ['time', 'taken', 'target'], true), 'summary-rfqs-focus' => ($item === 'j' && $key === 'time') || ($item === 'h' && $key === 'won')])>{{ $heading }}</th>
                        @endforeach
                        <th>Status now</th>
                    </tr>
                </thead>
                @forelse ($rows as $rfqRow)
                    @php
                        $rfq = $rfqRow['rfq'];
                        // A line a part — for m, a line a rejection of it.
                        $lines = $item === 'm'
                            ? $rfqRow['parts']->flatMap(fn (array $part) => collect($part['rejections'])->map(fn (array $rejection) => $part + ['rejection' => $rejection]))
                            : $rfqRow['parts'];
                        $span = $lines->count();
                    @endphp
                    <tbody data-evaluation-rfq="{{ $rfq->rfq_number }}">
                        @foreach ($lines as $part)
                            <tr>
                                @if ($loop->first)
                                    <td rowspan="{{ $span }}">
                                        @can('rfqs.view')
                                            <a href="{{ $rfq->detailsUrl($rfqRow['parts']->count() === 1 ? $part['part'] : null) }}" class="fw-semibold text-nowrap">{{ $rfq->rfq_number }}</a>
                                        @else
                                            <span class="fw-semibold text-nowrap">{{ $rfq->rfq_number }}</span>
                                        @endcan
                                        @if ($rfq->subject)
                                            <div class="text-muted-soft small summary-rfqs-subject">{{ $rfq->subject }}</div>
                                        @endif
                                    </td>
                                    <td rowspan="{{ $span }}" class="text-nowrap">{{ $rfq->wc_number ?: '—' }}</td>
                                    <td rowspan="{{ $span }}"><span class="badge {{ $rfq->priorityBadgeClass() }}">{{ $rfq->priorityLabel() }}</span></td>
                                    <td rowspan="{{ $span }}" class="text-end {{ $item === 'l' ? 'summary-rfqs-focus fw-semibold' : '' }}">{{ number_format($rfqRow['items']) }}</td>
                                @endif
                                @if ($anySplit)
                                    <td class="text-nowrap">{{ $rfq->isSplit() ? 'P'.$part['part'].' of P'.$rfq->splitTotal() : '—' }}</td>
                                @endif
                                @foreach (array_keys($columns) as $key)
                                    @switch($key)
                                        @case('received')
                                            <td class="text-nowrap">{!! $part['received'] ? e($at($part['received'])) : ($part['receivedAt'] ? $notIn($part['receivedAt']) : '—') !!}</td>
                                            @break
                                        @case('finalized')
                                            <td class="text-nowrap">{!! $part['finalized'] ? e($at($part['finalized'])) : ($part['finalizedAt'] ? $notIn($part['finalizedAt']) : '<span class="text-muted-soft">Not finalized</span>') !!}</td>
                                            @break
                                        @case('time')
                                            <td class="text-end text-nowrap {{ $item === 'j' ? 'summary-rfqs-focus fw-semibold' : '' }}">
                                                @if ($part['seconds'] !== null)
                                                    {{ $duration($part['seconds']) }}
                                                    <div class="small text-muted-soft">{{ number_format($part['seconds'] / 3600, 2) }} hours</div>
                                                @else
                                                    —
                                                @endif
                                            </td>
                                            @break
                                        @case('won')
                                            <td class="text-nowrap {{ $item === 'h' ? 'summary-rfqs-focus' : '' }}">{!! $part['won'] ? e($at($part['won'])) : '<span class="text-muted-soft">Not in '.e($monthLabel).'</span>' !!}</td>
                                            @break
                                        @case('rejected')
                                            <td class="text-nowrap">{{ $at($part['rejection']['at']) }}</td>
                                            @break
                                        @case('by')
                                            <td class="text-nowrap">
                                                @if ($part['rejection']['by'])
                                                    <span class="d-inline-flex align-items-center gap-2">
                                                        <x-avatar :user="$part['rejection']['by']" class="assignee-avatar" />
                                                        <span>{{ $part['rejection']['by']->name }}</span>
                                                    </span>
                                                @else
                                                    —
                                                @endif
                                            </td>
                                            @break
                                        @case('reason')
                                            <td class="rfq-request-reason">{{ $part['rejection']['reason'] ?: '—' }}</td>
                                            @break
                                        @case('taken')
                                            <td class="text-end text-nowrap text-danger fw-semibold">{{ $duration($part['overdue']['seconds']) }}</td>
                                            @break
                                        @case('target')
                                            <td class="text-end text-nowrap">{{ $duration($part['overdue']['target']) }}</td>
                                            @break
                                        @case('finished')
                                            <td class="text-nowrap">{{ $part['overdue']['open'] ? 'Still with them' : $at($part['overdue']['at']) }}</td>
                                            @break
                                        @case('overdue')
                                            <td class="text-nowrap">
                                                @if ($part['overdue'])
                                                    <span class="badge badge-soft-danger">Over by {{ $duration($part['overdue']['seconds'] - $part['overdue']['target']) }}</span>
                                                @else
                                                    <span class="text-muted-soft">On time</span>
                                                @endif
                                            </td>
                                            @break
                                    @endswitch
                                @endforeach
                                <td>@include('admin.reports.performance._rfq_status_now', ['rfq' => $rfq, 'part' => $part['part'], 'customerNow' => $part['customerNow']])</td>
                            </tr>
                        @endforeach
                    </tbody>
                @empty
                    <tbody>
                        <tr>
                            <td colspan="{{ $width }}" class="text-center text-muted-soft py-4">No RFQs.</td>
                        </tr>
                    </tbody>
                @endforelse
                @if ($rows->isNotEmpty())
                    <tfoot>
                        <tr class="report-total">
                            <th colspan="3">{{ trans_choice('1 RFQ|:count RFQs', $rows->count(), ['count' => number_format($rows->count())]) }}</th>
                            <th class="text-end {{ $item === 'l' ? 'summary-rfqs-focus' : '' }}">{{ number_format($rows->sum('items')) }}</th>
                            <th colspan="{{ $width - 4 }}">
                                @if ($item === 'j' && $finalizedSeconds->isNotEmpty())
                                    <span class="fw-normal">Average of {{ trans_choice('1 part|:count parts', $finalizedSeconds->count(), ['count' => $finalizedSeconds->count()]) }}: <strong>{{ $value }}</strong></span>
                                @endif
                            </th>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
    @endif

    <ul class="small text-muted-soft mt-3 mb-0 ps-3">
        @switch($item)
            @case('a')
                <li>A working day is a day of their working week that wasn't a company holiday or a full-day leave HR approved. A half day still counts.</li>
                <li>Days before they joined, or after they were deactivated, don't count.</li>
                @break
            @case('b')
                <li>Each working day expects RFQs by how long they'd been with the company that day, counted in working days from the day they joined. From the day they were made permanent, every day expects the permanent figure.</li>
                <li>Without a join date, every working day expects the full figure. Join and permanent dates are on their user page; the figures are in Settings → Monthly KPI.</li>
                @break
            @case('g')
            @case('k')
                <li>The calls they entered for each day, on their dashboard or the Sourcing Summary.</li>
                @if ($item === 'g')
                    <li>Every successful call in the month counts, even on a day that wasn't a working day; they're divided by the working days (a).</li>
                @endif
                @break
            @case('c')
            @case('l')
                <li>Received: when they first started on a part, else when it was given to them.</li>
                <li>An RFQ counts once, with all its items, however many of its parts they had.</li>
                @break
            @case('d')
            @case('e')
            @case('j')
                <li>Finalized: Sourcing's Finalize, in {{ $monthLabel }}. A part rejected or returned after it was finalized counts again only when it's finalized again.</li>
                <li>Working time: from receiving the part to finalizing it, in their working hours only.</li>
                @if ($item === 'j')
                    <li>The average is over the parts, so each part of a split RFQ counts.</li>
                @else
                    <li>An RFQ counts once, however many of its parts they finalized.</li>
                @endif
                @break
            @case('f')
                <li>Every RFQ in either figure. One received before {{ $monthLabel }} and finalized in it counts in completed (d) only; one received in it and not finalized yet, in received (c) only.</li>
                @break
            @case('h')
            @case('i')
                <li>Won: the General Manager approved it in {{ $monthLabel }}, whenever it was finalized.</li>
                @if ($item === 'i')
                    <li>Every RFQ finalized in {{ $monthLabel }} or won in it.</li>
                @endif
                @break
            @case('m')
                <li>A reviewer's Reject back to them. A Return for changes doesn't count.</li>
                <li>An RFQ counts once, however many times it was rejected.</li>
                @break
            @case('n')
            @case('o')
                <li>Sourcing time: every round they had the part, in working hours, leaving out leave, against the target for its priority.</li>
                <li>Counted when their work on it last finished, or today while it's still with them.</li>
                @break
        @endswitch
        @unless ($isDays)
            <li>Status now: where each part is today, so it may have moved on since.</li>
        @endunless
    </ul>
</div>
